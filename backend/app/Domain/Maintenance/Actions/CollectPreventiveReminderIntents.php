<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ProjectPreventiveReminderSignals;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderConfig;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderRecipients;
use App\Domain\Maintenance\Queries\ResolveServiceSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Internal system collection, not an HTTP command. Never accept projected
 * signals, recipient IDs, a clock, a stage or a repeat slot from a client.
 * Pending delivery rows are the durable outbox; no job/inbox writes here.
 */
final class CollectPreventiveReminderIntents
{
    public function __construct(
        private readonly ResolvePreventiveReminderConfig $configs,
        private readonly ResolvePreventiveReminderRecipients $recipients,
        private readonly ResolveServiceSchedule $services,
        private readonly ResolveDocumentMonitoring $documents,
        private readonly ProjectPreventiveReminderSignals $project,
    ) {}

    /** @return array{status:string,signal_ids:array,delivery_ids:array,blocked_event_ids:array} */
    public function collect(int $profileId): array
    {
        // Locate outside the transaction so the first consistent read of the
        // histories follows the root locks (MySQL repeatable-read).
        $assetId = MaintenanceVehicleProfile::query()->whereKey($profileId)->value('asset_id');
        abort_if($assetId === null, 404);

        return DB::transaction(function () use ($profileId, $assetId): array {
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($profileId);
            if ((int) $profile->asset_id !== (int) $asset->id) {
                throw new PreventiveReminderConflict('Relasi aset dan profil berubah.');
            }
            $profile->setRelation('asset', $asset);
            $result = ['status' => 'collected', 'signal_ids' => [], 'delivery_ids' => [], 'blocked_event_ids' => []];
            if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)) {
                return array_replace($result, ['status' => 'ineligible_asset']);
            }
            // Publication holds Company exclusively; collectors only share it.
            // Existing Asset/Profile-rooted writes remain serialized. Retry
            // actual deadlocks, not external side effects.
            $company = Company::query()->sharedLock()->find($asset->company_id);
            if ($company === null) {
                return array_replace($result, ['status' => 'missing_company']);
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $local = $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE);
            $day = $local->toDateString();
            if ($profile->created_at->greaterThan($at) || $local->format('H:i') < MaintenanceReminderConfigVersion::SCAN_TIME) {
                return array_replace($result, ['status' => 'before_scan_or_profile_not_current']);
            }
            $resolved = $this->configs->resolve((int) $company->id, $at);
            if ($resolved['status'] !== 'enabled') {
                return array_replace($result, ['status' => 'config_'.$resolved['status']]);
            }
            $config = $resolved['version'];
            $candidates = [];
            foreach ($profile->maintenancePlans()->get() as $plan) {
                $plan->setRelation('vehicleProfile', $profile);
                $candidate = $this->project->service($this->services->resolve($plan, $at));
                if ($candidate !== null) {
                    $candidates[] = $candidate;
                }
            }
            foreach (MaintenanceDocumentRequirement::TYPES as $type) {
                array_push($candidates, ...$this->project->documents($this->documents->resolve($profile, $type, $at)));
            }
            if ($candidates === []) {
                return $result;
            }
            $sources = $this->recipients->resolve($profile, $config, $at);
            foreach ($candidates as $candidate) {
                $signal = $this->persistSignal($candidate, $at);
                $result['signal_ids'][] = (int) $signal->id;
                if ($sources === []) {
                    $blocked = $signal->events()->where('blocked_day', $day)->lockForUpdate()->first();
                    if ($blocked === null) {
                        $blocked = new MaintenanceReminderEvent();
                        $blocked->forceFill([
                            'signal_id' => $signal->id, 'event' => 'blocked_no_recipient',
                            'blocked_day' => $day, 'attempt_no' => 0,
                            'reason_code' => 'no_eligible_ga_or_pic', 'created_at' => $at,
                        ])->save();
                        $result['blocked_event_ids'][] = (int) $blocked->id;
                    }
                    continue;
                }
                foreach ($sources as $source) {
                    $slot = $this->nextSlot($signal, $source['recipient_user_id'], $at);
                    if ($slot === null) {
                        continue;
                    }
                    $delivery = new MaintenanceReminderDelivery();
                    $delivery->forceFill($source + [
                        'signal_id' => $signal->id, 'owner_company_id' => $signal->owner_company_id,
                        'vehicle_profile_id' => $signal->vehicle_profile_id, 'stage' => $signal->stage,
                        'config_version_id' => $config->id, 'channel' => MaintenanceReminderConfigVersion::CHANNEL,
                        'repeat_slot' => $slot, 'scheduled_for' => $day, 'created_at' => $at,
                    ])->save();
                    $result['delivery_ids'][] = (int) $delivery->id;
                }
            }

            return $result;
        }, attempts: 3);
    }

    private function persistSignal(array $candidate, CarbonImmutable $at): MaintenanceReminderSignal
    {
        $identity = [
            'owner_company_id' => $candidate['owner_company_id'], 'vehicle_profile_id' => $candidate['vehicle_profile_id'],
            'asset_id' => $candidate['asset_id'], 'kind' => $candidate['kind'], 'stage' => $candidate['stage'],
            'plan_id' => $candidate['kind'] === 'service' ? $candidate['subject_id'] : null,
            'cycle_id' => $candidate['kind'] === 'service' ? $candidate['baseline_id'] : null,
            'requirement_id' => $candidate['kind'] !== 'service' ? $candidate['subject_id'] : null,
            'document_version_id' => $candidate['kind'] === 'document_expiry' ? $candidate['baseline_id'] : null,
            'check_id' => $candidate['kind'] === 'document_check' ? $candidate['baseline_id'] : null,
        ];
        $row = MaintenanceReminderSignal::query()->where('signal_key', $candidate['signal_key'])->lockForUpdate()->first();
        if ($row !== null) {
            foreach ($identity as $field => $expected) {
                $actual = $row->{$field};
                if ($actual !== $expected) {
                    throw new PreventiveReminderConflict('Identitas signal tidak konsisten.');
                }
            }
            if ($row->created_at->greaterThan($at) || $row->as_of_date->toDateString() > $candidate['as_of_date']) {
                throw new PreventiveReminderConflict('Histori signal berada di masa depan.');
            }

            return $row;
        }
        $row = new MaintenanceReminderSignal();
        $row->forceFill($identity + [
            'signal_key' => $candidate['signal_key'], 'as_of_date' => $candidate['as_of_date'],
            'details' => $candidate['details'], 'created_at' => $at,
        ])->save();

        return $row;
    }

    private function nextSlot(MaintenanceReminderSignal $signal, int $recipientId, CarbonImmutable $at): ?int
    {
        $last = $signal->deliveries()->where('recipient_user_id', $recipientId)
            ->where('channel', MaintenanceReminderConfigVersion::CHANNEL)
            ->orderByDesc('repeat_slot')->lockForUpdate()->first();
        if ($last === null) {
            return 0;
        }
        if (! in_array($signal->stage, ['overdue', 'expired'], true)) {
            return null;
        }
        // No repeat if pending, terminal failure or suppression. The
        // delivery worker owns retry and terminal state transitions.
        $terminal = $last->events()->where('terminal_slot', 1)->lockForUpdate()->first();
        if ($terminal === null || $terminal->event !== 'sent' || $terminal->notification_id === null
            || $terminal->created_at->lessThan($last->created_at) || $terminal->created_at->greaterThan($at)
            || $last->repeat_slot >= 4294967295) {
            return null;
        }
        $local = $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();
        $next = $terminal->created_at->copy()->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)
            ->addDays(MaintenanceReminderConfigVersion::REPEAT_DAYS)->toDateString();

        return $local >= $next ? $last->repeat_slot + 1 : null;
    }
}
