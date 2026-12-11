<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Notifications\PreventiveReminderNotification;
use App\Domain\Maintenance\Queries\ProjectPreventiveReminderSignals;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderConfig;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderRecipients;
use App\Domain\Maintenance\Queries\ResolveServiceSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Internal atomic database-only delivery. No external transport, public
 * trigger, queue claim, scheduler or automatic retry on terminal outcomes.
 */
final class DeliverPreventiveReminder
{
    public function __construct(
        private readonly ResolvePreventiveReminderConfig $configs,
        private readonly ResolvePreventiveReminderRecipients $recipients,
        private readonly ResolveServiceSchedule $services,
        private readonly ResolveDocumentMonitoring $documents,
        private readonly ProjectPreventiveReminderSignals $project,
    ) {}

    /** @return array{status:string,replayed:bool,event_id:?int} */
    public function deliver(int $deliveryId): array
    {
        if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
            return $this->result('disabled');
        }
        // Locate before root locks so the first consistent read of actual
        // histories is made after locks, as in the collector. Production
        // caller must not nest inside a pre-existing stale snapshot.
        $locator = MaintenanceReminderDelivery::query()->findOrFail($deliveryId);
        $assetId = MaintenanceVehicleProfile::query()->whereKey($locator->vehicle_profile_id)->value('asset_id');
        if ($assetId === null) {
            throw new PreventiveReminderConflict('Profil delivery tidak tersedia.');
        }

        return DB::transaction(function () use ($locator, $assetId, $deliveryId): array {
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($locator->vehicle_profile_id);
            if ((int) $profile->asset_id !== (int) $asset->id) {
                throw new PreventiveReminderConflict('Relasi profil delivery tidak konsisten.');
            }
            $profile->setRelation('asset', $asset);
            $company = Company::query()->sharedLock()->find($asset->company_id);
            if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
                return $this->result('disabled');
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $day = $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();

            // Asset/Profile root serializes collector and delivery. Resolve
            // config and lock eligible recipients before locking ledger rows.
            $resolved = $company === null ? null : $this->configs->resolve((int) $company->id, $at);
            $config = ($resolved['status'] ?? null) === 'enabled' ? $resolved['version'] : null;
            $sources = $config === null ? [] : $this->recipients->resolve($profile, $config, $at);
            $signal = MaintenanceReminderSignal::query()->lockForUpdate()->findOrFail($locator->signal_id);
            $delivery = MaintenanceReminderDelivery::query()->lockForUpdate()->findOrFail($deliveryId);
            if ($delivery->signal_id !== $signal->id || $delivery->vehicle_profile_id !== $profile->id
                || $signal->vehicle_profile_id !== $profile->id || $signal->asset_id !== $asset->id
                || $delivery->owner_company_id !== $signal->owner_company_id || $delivery->stage !== $signal->stage
                || $delivery->channel !== MaintenanceReminderConfigVersion::CHANNEL) {
                throw new PreventiveReminderConflict('Identitas delivery tidak konsisten.');
            }

            $events = $delivery->events()->reorder('id')->lockForUpdate()->get();
            $terminal = $events->firstWhere('terminal_slot', 1);
            if ($terminal !== null) {
                // Historical success remains success even if inbox retention
                // later removes the notification. Never recreate it.
                return $this->result($terminal->event, true, $terminal->id);
            }
            if ($delivery->created_at->greaterThan($at) || $signal->created_at->greaterThan($delivery->created_at)
                || $signal->as_of_date->toDateString() > $day) {
                throw new PreventiveReminderConflict('Histori delivery tidak konsisten.');
            }
            if ($delivery->scheduled_for->toDateString() > $day) {
                return $this->result('not_due');
            }
            // D1 accepts a pristine intent or a truthful queue handoff.
            // D2 will extend the ledger transition rules for bounded retries
            // and recovery; never guess the outcome of an unfinished attempt.
            if ($events->count() > 1 || ($events->isNotEmpty()
                && ($events->first()->event !== 'queued' || $events->first()->attempt_no !== 0
                    || $events->first()->created_at->lessThan($delivery->created_at)
                    || $events->first()->created_at->greaterThan($at)))) {
                throw new PreventiveReminderConflict('Histori percobaan memerlukan rekonsiliasi.');
            }

            $reason = null;
            $candidate = null;
            if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
                || $profile->created_at->greaterThan($at)) {
                $reason = 'asset_ineligible';
            } elseif ((int) $asset->company_id !== (int) $delivery->owner_company_id) {
                $reason = 'owner_changed';
            } elseif ($config === null) {
                $reason = 'config_not_enabled';
            } elseif (! isset($sources[$delivery->recipient_user_id])) {
                $reason = 'recipient_ineligible';
            } else {
                $candidate = $this->currentCandidate($signal, $profile, $at);
                if ($candidate === null) {
                    $reason = 'signal_not_current';
                }
            }
            if ($reason !== null) {
                $event = $this->event($delivery, 'suppressed', 0, $reason, $at, terminal: true);

                return $this->result('suppressed', false, $event->id);
            }

            // Configuration and assignment may have changed since collection.
            // A still eligible recipient can receive this original slot;
            // its original source mapping is immutable historical evidence.
            $notificationId = PreventiveReminderNotification::id($delivery->id);
            if (DB::table('notifications')->where('id', $notificationId)->lockForUpdate()->exists()) {
                throw new PreventiveReminderConflict('Identitas notifikasi sudah ada tanpa hasil terminal.');
            }
            $recipient = User::query()->findOrFail($delivery->recipient_user_id);
            $this->event($delivery, 'attempt_started', 1, 'database_delivery_started', $at);
            DB::table('notifications')->insert([
                'id' => $notificationId,
                'type' => PreventiveReminderNotification::TYPE,
                'notifiable_type' => $recipient->getMorphClass(),
                'notifiable_id' => $recipient->id,
                'data' => json_encode(PreventiveReminderNotification::data($delivery, $candidate), JSON_THROW_ON_ERROR),
                'read_at' => null, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $event = $this->event($delivery, 'sent', 1, 'database_notification_created', $at, terminal: true, notificationId: $notificationId);

            return $this->result('sent', false, $event->id);
        }, attempts: 3);
    }

    private function currentCandidate(MaintenanceReminderSignal $signal, MaintenanceVehicleProfile $profile, CarbonImmutable $at): ?array
    {
        if ($signal->kind === 'service') {
            $plan = $profile->maintenancePlans()->whereKey($signal->plan_id)->first();
            if ($plan === null) {
                return null;
            }
            $plan->setRelation('vehicleProfile', $profile);
            $candidate = $this->project->service($this->services->resolve($plan, $at));
            $candidates = $candidate === null ? [] : [$candidate];
            $subject = $signal->plan_id;
            $baseline = $signal->cycle_id;
        } else {
            $requirement = $profile->documentRequirements()->whereKey($signal->requirement_id)->first();
            if ($requirement === null) {
                return null;
            }
            $candidates = $this->project->documents($this->documents->resolve($profile, $requirement->document_type, $at));
            $subject = $signal->requirement_id;
            $baseline = $signal->kind === 'document_expiry' ? $signal->document_version_id : $signal->check_id;
        }
        foreach ($candidates as $candidate) {
            if ($candidate['kind'] === $signal->kind && $candidate['stage'] === $signal->stage
                && $candidate['subject_id'] === $subject && $candidate['baseline_id'] === $baseline
                && $candidate['owner_company_id'] === $signal->owner_company_id
                && $candidate['vehicle_profile_id'] === $signal->vehicle_profile_id
                && $candidate['asset_id'] === $signal->asset_id
                && hash_equals($signal->signal_key, $candidate['signal_key'])) {
                return $candidate;
            }
        }

        return null;
    }

    private function event(MaintenanceReminderDelivery $delivery, string $kind, int $attempt, string $reason,
        CarbonImmutable $at, bool $terminal = false, ?string $notificationId = null): MaintenanceReminderEvent
    {
        $event = new MaintenanceReminderEvent();
        $event->forceFill([
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => $kind, 'attempt_no' => $attempt, 'reason_code' => $reason,
            'terminal_slot' => $terminal ? 1 : null, 'outcome_slot' => $terminal ? 1 : null,
            'notification_id' => $notificationId, 'created_at' => $at,
        ])->save();

        return $event;
    }

    private function result(string $status, bool $replayed = false, ?int $eventId = null): array
    {
        return ['status' => $status, 'replayed' => $replayed, 'event_id' => $eventId];
    }
}
