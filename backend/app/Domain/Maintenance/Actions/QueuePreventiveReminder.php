<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Jobs\DeliverPreventiveReminderJob;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Initial handoff and bounded orphan recovery, under the same root locks. */
final class QueuePreventiveReminder
{
    /**
     * If invoked during collection, defer until outer commit. Rollback
     * discards the callback. No caller receives a queued claim before commit.
     */
    public function request(int $deliveryId): string
    {
        if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
            return 'disabled';
        }
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->enqueue($deliveryId));

            return 'deferred_until_commit';
        }

        return $this->enqueue($deliveryId);
    }

    public function recover(int $deliveryId): string
    {
        if (! $this->recoveryEnabled()) {
            return 'disabled';
        }
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->enqueue($deliveryId, true));

            return 'deferred_until_commit';
        }

        return $this->enqueue($deliveryId, true);
    }

    private function recoveryEnabled(): bool
    {
        return config('maintenance.preventive_reminders.automation_enabled') === true
            && config('maintenance.preventive_reminders.orphan_recovery_enabled') === true
            && config('maintenance.preventive_reminders.delivery_enabled') === true;
    }

    private function enqueue(int $deliveryId, bool $recover = false): string
    {
        if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
            return 'disabled';
        }
        if ($recover && ! $this->recoveryEnabled()) {
            return 'disabled';
        }
        $locator = MaintenanceReminderDelivery::query()->findOrFail($deliveryId);
        $assetId = MaintenanceVehicleProfile::query()->whereKey($locator->vehicle_profile_id)->value('asset_id');
        if ($assetId === null) {
            throw new PreventiveReminderConflict('Profil delivery tidak tersedia.');
        }

        return DB::transaction(function () use ($locator, $deliveryId, $assetId, $recover): string {
            // Same root order as collector and delivery. Handoff does not
            // decide actual eligibility; worker always re-resolves it.
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($locator->vehicle_profile_id);
            $signal = MaintenanceReminderSignal::query()->lockForUpdate()->findOrFail($locator->signal_id);
            $delivery = MaintenanceReminderDelivery::query()->lockForUpdate()->findOrFail($deliveryId);
            if ($profile->asset_id !== $asset->id || $signal->asset_id !== $asset->id
                || $signal->vehicle_profile_id !== $profile->id || $delivery->vehicle_profile_id !== $profile->id
                || $delivery->signal_id !== $signal->id || $delivery->owner_company_id !== $signal->owner_company_id
                || $delivery->stage !== $signal->stage || $delivery->channel !== MaintenanceReminderConfigVersion::CHANNEL) {
                throw new PreventiveReminderConflict('Identitas handoff tidak konsisten.');
            }
            if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
                return 'disabled';
            }
            if ($recover && ! $this->recoveryEnabled()) {
                return 'disabled';
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $day = $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();
            if ($delivery->scheduled_for->toDateString() > $day) {
                return 'not_due';
            }
            if ($delivery->created_at->greaterThan($at) || $signal->created_at->greaterThan($delivery->created_at)) {
                throw new PreventiveReminderConflict('Histori handoff tidak konsisten.');
            }

            $events = $delivery->events()->reorder('id')->lockForUpdate()->get();
            if ($events->contains('terminal_slot', 1)) {
                return 'terminal';
            }
            if ($recover) {
                if ($events->isEmpty() || $events->first()->event !== 'queued' || $events->first()->attempt_no !== 0) {
                    return 'not_recoverable';
                }
                $limit = $delivery->configVersion()->firstOrFail()->max_attempts;
                if ($limit < 1 || $limit > 10) {
                    throw new PreventiveReminderConflict('Batas percobaan recovery tidak konsisten.');
                }
                [, $retryAt] = DeliverPreventiveReminder::nextAttempt($delivery, $events, $at, $limit);
                $lastAt = CarbonImmutable::instance($events->last()->created_at)->utc();
                if ($at->lessThan($lastAt->addSeconds(900)) || ($retryAt !== null && $at->lessThan($retryAt))) {
                    return 'grace_period';
                }
                if (DB::table('maintenance_reminder_queue_recoveries')->where('delivery_id', $delivery->id)->exists()) {
                    return 'recovery_exhausted';
                }
            } elseif ($events->contains('event', 'queued')) {
                return 'already_queued';
            } elseif ($events->isNotEmpty()) {
                throw new PreventiveReminderConflict('Histori handoff memerlukan rekonsiliasi.');
            }

            $queue = Queue::connection(DeliverPreventiveReminderJob::CONNECTION);
            if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()
                || config('queue.connections.'.DeliverPreventiveReminderJob::CONNECTION.'.table') !== 'jobs'
                || (int) config('queue.connections.'.DeliverPreventiveReminderJob::CONNECTION.'.retry_after') <= 60) {
                throw new PreventiveReminderConflict('Queue Maintenance harus menggunakan database ledger yang sama dengan retry_after di atas timeout.');
            }
            if ($recover) {
                // Match exact displayName, never deserialize queued payloads.
                // Treat all jobs as live, including reserved/expired/delayed.
                // Laravel is responsible for reclaiming expired reservations.
                $tag = DeliverPreventiveReminderJob::class.':'.$delivery->id;
                $matches = "JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(payload) THEN payload ELSE '{}' END, '$.displayName')) = ?";
                if (DB::table('jobs')->where('queue', DeliverPreventiveReminderJob::QUEUE)
                    ->whereRaw($matches, [$tag])->lockForUpdate()->first(['id']) !== null) {
                    return 'job_exists';
                }
                // Do not redrive if the configured failure store cannot be
                // reliably inspected. No automatic retry of failed_jobs.
                $failed = config('queue.failed');
                if (! in_array($failed['driver'] ?? null, ['database', 'database-uuids'], true)
                    || ($failed['table'] ?? null) !== 'failed_jobs'
                    || DB::connection($failed['database'] ?? null) !== DB::connection()) {
                    return 'failure_store_unavailable';
                }
                if (DB::table('failed_jobs')->where('queue', DeliverPreventiveReminderJob::QUEUE)
                    ->where('connection', DeliverPreventiveReminderJob::CONNECTION)
                    ->whereRaw($matches, [$tag])->lockForUpdate()->first(['id']) !== null) {
                    return 'transport_failed';
                }
                // If an inbox row exists without sent terminal evidence, do
                // not enqueue work that would silently adopt or overwrite it.
                if (DB::table('notifications')->where('id', \App\Domain\Maintenance\Notifications\PreventiveReminderNotification::id($delivery->id))
                    ->lockForUpdate()->first(['id']) !== null) {
                    throw new PreventiveReminderConflict('Notifikasi tanpa hasil terminal memerlukan rekonsiliasi.');
                }
            }
            // The intent has committed. In this separate transaction force
            // immediate database push (not a nested afterCommit callback);
            // workers cannot see either row until both commit.
            $job = (new DeliverPreventiveReminderJob($delivery->id))->beforeCommit();
            $jobId = $queue->push($job, '', DeliverPreventiveReminderJob::QUEUE);
            if (! is_numeric($jobId) || ! DB::table('jobs')->where('id', $jobId)
                ->where('queue', DeliverPreventiveReminderJob::QUEUE)->exists()) {
                throw new PreventiveReminderConflict('Queue handoff tidak tersimpan.');
            }
            if ($recover) {
                DB::table('maintenance_reminder_queue_recoveries')->insert([
                    'delivery_id' => $delivery->id, 'job_id' => (int) $jobId,
                    'created_at' => $at,
                ]);

                return 'recovered';
            }
            $event = new MaintenanceReminderEvent();
            $event->forceFill([
                'signal_id' => $signal->id, 'delivery_id' => $delivery->id, 'event' => 'queued',
                'attempt_no' => 0, 'reason_code' => 'database_queue_handoff', 'created_at' => $at,
            ])->save();

            return 'queued';
        }, attempts: 3);
    }
}
