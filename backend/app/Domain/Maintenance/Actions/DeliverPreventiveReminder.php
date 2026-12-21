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
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Internal atomic database-only delivery. No external transport, public
 * trigger, scheduler or automatic retry on terminal outcomes. Bounded
 * database-only retry is explicit; the queue adapter will use that path.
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
        return $this->execute($deliveryId, false);
    }

    /** Internal bounded retry path. Never bind directly to an HTTP route. */
    public function deliverWithRetry(int $deliveryId): array
    {
        return $this->execute($deliveryId, true);
    }

    private function execute(int $deliveryId, bool $bounded): array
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

        return DB::transaction(function () use ($locator, $assetId, $deliveryId, $bounded): array {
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
            $limit = 1;
            $attempt = 1;
            if ($bounded) {
                // Pin retry budget to the original intent's config, not a
                // newer publication. Current config still gates eligibility.
                $limit = $delivery->configVersion()->firstOrFail()->max_attempts;
                if ($limit < 1 || $limit > 10) {
                    throw new PreventiveReminderConflict('Batas percobaan delivery tidak konsisten.');
                }
                [$attempt, $retryAt] = self::nextAttempt($delivery, $events, $at, $limit);
                if ($retryAt !== null && $at->lessThan($retryAt)) {
                    return $this->result('backoff') + ['retry_at' => $retryAt->toIso8601String()];
                }
            } elseif ($events->count() > 1 || ($events->isNotEmpty()
                && ($events->first()->event !== 'queued' || $events->first()->attempt_no !== 0
                    || $events->first()->created_at->lessThan($delivery->created_at)
                    || $events->first()->created_at->greaterThan($at)))) {
                // Legacy one-shot path cannot bypass a retry ledger.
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
                $event = $this->event($delivery, 'suppressed', $attempt === 1 ? 0 : $attempt, $reason, $at, terminal: true);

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
            $this->event($delivery, 'attempt_started', $attempt, 'database_delivery_started', $at);
            $write = function () use ($delivery, $candidate, $notificationId, $recipient, $attempt, $at): MaintenanceReminderEvent {
                DB::table('notifications')->insert([
                    'id' => $notificationId,
                    'type' => PreventiveReminderNotification::TYPE,
                    'notifiable_type' => $recipient->getMorphClass(),
                    'notifiable_id' => $recipient->id,
                    'data' => json_encode(PreventiveReminderNotification::data($delivery, $candidate), JSON_THROW_ON_ERROR),
                    'read_at' => null, 'created_at' => $at, 'updated_at' => $at,
                ]);

                return $this->event($delivery, 'sent', $attempt, 'database_notification_created', $at,
                    terminal: true, notificationId: $notificationId);
            };
            if (! $bounded) {
                $event = $write();

                return $this->result('sent', false, $event->id);
            }

            // Keep root locks and attempt start in the outer transaction.
            // Roll back inbox + sent together at a nested savepoint before
            // recording a known failed database write. No external I/O.
            $connection = DB::connection();
            $level = $connection->transactionLevel();
            try {
                $event = $connection->transaction($write, attempts: 1);
            } catch (Throwable $exception) {
                // Deadlocks, lost connections, unknown commit/rollback state,
                // and unexpected programming errors are NOT known outcomes.
                // Let the outer transaction fail; worker recovery is D2B/D3.
                if (! $this->knownWriteFailure($exception)
                    || $connection->transactionLevel() !== $level || ! $connection->getPdo()->inTransaction()) {
                    throw $exception;
                }
                $failedAt = CarbonImmutable::now('UTC')->startOfSecond();
                if ($failedAt->lessThan($at)) {
                    throw new PreventiveReminderConflict('Waktu percobaan mundur.');
                }
                $terminal = $attempt >= $limit;
                $event = $this->event($delivery, $terminal ? 'failed' : 'retryable_failure', $attempt,
                    'database_notification_write_failed', $failedAt, terminal: $terminal, outcome: true);

                return $this->result($event->event, false, $event->id)
                    + ($terminal ? [] : ['retry_at' => $failedAt->addSeconds(self::backoffSeconds($attempt))->toIso8601String()]);
            }

            return $this->result('sent', false, $event->id);
        }, attempts: 3);
    }

    /** @return array{0:int,1:?CarbonImmutable} */
    public static function nextAttempt(MaintenanceReminderDelivery $delivery, Collection $events, CarbonImmutable $at, int $limit): array
    {
        $attempt = 1;
        $started = false;
        $retryAt = null;
        $last = $delivery->created_at;
        foreach ($events as $i => $event) {
            if ($event->created_at->lessThan($last) || $event->created_at->greaterThan($at)) {
                throw new PreventiveReminderConflict('Histori percobaan memerlukan rekonsiliasi.');
            }
            $last = $event->created_at;
            if ($i === 0 && $event->event === 'queued' && $event->attempt_no === 0) {
                continue;
            }
            if ($event->attempt_no !== $attempt || $attempt > $limit) {
                throw new PreventiveReminderConflict('Histori percobaan memerlukan rekonsiliasi.');
            }
            if (! $started && $event->event === 'attempt_started'
                && ($retryAt === null || $event->created_at->greaterThanOrEqualTo($retryAt))) {
                $started = true;

                continue;
            }
            if ($started && $event->event === 'retryable_failure' && $event->outcome_slot === 1 && $attempt < $limit) {
                $retryAt = CarbonImmutable::instance($event->created_at)->utc()->addSeconds(self::backoffSeconds($attempt));
                $attempt++;
                $started = false;

                continue;
            }
            throw new PreventiveReminderConflict('Histori percobaan memerlukan rekonsiliasi.');
        }
        if ($started || $attempt > $limit) {
            throw new PreventiveReminderConflict('Histori percobaan memerlukan rekonsiliasi.');
        }

        return [$attempt, $retryAt];
    }

    public static function backoffSeconds(int $attempt): int
    {
        return match ($attempt) {
            1 => 60,
            2 => 300,
            default => 900,
        };
    }

    private function knownWriteFailure(Throwable $exception): bool
    {
        if ($exception instanceof QueryException) {
            // Only row-local data/integrity failures on this savepoint.
            return in_array(substr((string) ($exception->errorInfo[0] ?? ''), 0, 2), ['22', '23'], true);
        }

        // Explicit application write failure, e.g. an event listener. PDO
        // errors and Laravel deadlock exceptions must escape to outer retry.
        return $exception instanceof RuntimeException && ! $exception instanceof PDOException
            && ! $exception instanceof \Illuminate\Database\DeadlockException;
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
        CarbonImmutable $at, bool $terminal = false, ?string $notificationId = null, bool $outcome = false): MaintenanceReminderEvent
    {
        $event = new MaintenanceReminderEvent();
        $event->forceFill([
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => $kind, 'attempt_no' => $attempt, 'reason_code' => $reason,
            'terminal_slot' => $terminal ? 1 : null, 'outcome_slot' => ($terminal || $outcome) ? 1 : null,
            'notification_id' => $notificationId, 'created_at' => $at,
        ])->save();

        return $event;
    }

    private function result(string $status, bool $replayed = false, ?int $eventId = null): array
    {
        return ['status' => $status, 'replayed' => $replayed, 'event_id' => $eventId];
    }
}
