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

/** Initial handoff only. Recovery of already queued nonterminal intents is D3. */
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

    private function enqueue(int $deliveryId): string
    {
        if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
            return 'disabled';
        }
        $locator = MaintenanceReminderDelivery::query()->findOrFail($deliveryId);
        $assetId = MaintenanceVehicleProfile::query()->whereKey($locator->vehicle_profile_id)->value('asset_id');
        if ($assetId === null) {
            throw new PreventiveReminderConflict('Profil delivery tidak tersedia.');
        }

        return DB::transaction(function () use ($locator, $deliveryId, $assetId): string {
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
            if ($events->contains('event', 'queued')) {
                return 'already_queued';
            }
            if ($events->isNotEmpty()) {
                throw new PreventiveReminderConflict('Histori handoff memerlukan rekonsiliasi.');
            }

            $queue = Queue::connection(DeliverPreventiveReminderJob::CONNECTION);
            if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()
                || config('queue.connections.'.DeliverPreventiveReminderJob::CONNECTION.'.table') !== 'jobs'
                || (int) config('queue.connections.'.DeliverPreventiveReminderJob::CONNECTION.'.retry_after') <= 60) {
                throw new PreventiveReminderConflict('Queue Maintenance harus menggunakan database ledger yang sama dengan retry_after di atas timeout.');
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
            $event = new MaintenanceReminderEvent();
            $event->forceFill([
                'signal_id' => $signal->id, 'delivery_id' => $delivery->id, 'event' => 'queued',
                'attempt_no' => 0, 'reason_code' => 'database_queue_handoff', 'created_at' => $at,
            ])->save();

            return 'queued';
        }, attempts: 3);
    }
}
