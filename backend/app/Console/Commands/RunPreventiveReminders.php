<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
use App\Domain\Maintenance\Actions\QueuePreventiveReminder;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Trusted console orchestration only, not a delivery or recovery override. */
final class RunPreventiveReminders extends Command
{
    public const LOCK_KEY = 'maintenance:preventive-reminders:orchestration:v1';
    private const LOCK_SECONDS = 3600;
    private const CHUNK_SIZE = 100;

    protected $signature = 'maintenance:preventive-reminders
        {--pending-only : Handoff existing pristine due intents without collecting new signals}';

    protected $description = 'Collect current preventive reminders and hand off committed pending intents';

    public static function enabled(): bool
    {
        return config('maintenance.preventive_reminders.automation_enabled') === true
            && config('maintenance.preventive_reminders.delivery_enabled') === true;
    }

    public function handle(CollectPreventiveReminderIntents $collector, QueuePreventiveReminder $handoff): int
    {
        if (! self::enabled()) {
            $this->info('Preventive reminder automation disabled.');

            return self::SUCCESS;
        }
        $at = CarbonImmutable::now('UTC')->startOfSecond();
        $local = $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE);
        $pendingOnly = (bool) $this->option('pending-only');
        if (! $pendingOnly && $local->format('H:i') < MaintenanceReminderConfigVersion::SCAN_TIME) {
            $this->info('Before daily collection time (08:00 WIB).');

            return self::SUCCESS;
        }

        // Shared by both scheduler entries and manual command runs. Use a
        // shared atomic-lock cache in multi-host deployments. TTL is not a
        // distributed fence; domain row locks remain the correctness guard.
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->info('Preventive reminder orchestration already running.');

            return self::SUCCESS;
        }

        $stats = [
            'profiles_scanned' => 0, 'signals_observed' => 0, 'intents_created' => 0,
            'blocked_events_created' => 0, 'handoffs_requested' => 0,
            'handoffs_queued' => 0, 'handoffs_deferred' => 0, 'errors' => 0,
            'orphan_recovered' => 0, 'orphan_deferred' => 0, 'orphan_review' => 0,
        ];
        try {
            if (! $pendingOnly) {
                $this->collect($collector, $at, $local->toDateString(), $stats);
            }
            if (self::enabled()) {
                $this->handoff($handoff, $stats);
            }
            if (self::enabled() && config('maintenance.preventive_reminders.orphan_recovery_enabled') === true) {
                $this->recover($handoff, $stats);
            }
            $this->line(json_encode($stats, JSON_THROW_ON_ERROR));

            return $stats['errors'] === 0 ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function collect(CollectPreventiveReminderIntents $collector, CarbonImmutable $at, string $day, array &$stats): void
    {
        $query = MaintenanceVehicleProfile::query()
            ->where('created_at', '<=', $at)
            ->whereHas('asset', fn ($asset) => $asset->where('is_active', true)
                ->whereIn('asset_type', ['vehicle', 'heavy_equipment']));
        $upper = (clone $query)->max('id');
        if ($upper === null) {
            return;
        }
        $query->where('id', '<=', $upper)->select('id')
            ->chunkById(self::CHUNK_SIZE, function ($profiles) use ($collector, $day, &$stats): bool {
                foreach ($profiles as $profile) {
                    if (! self::enabled() || CarbonImmutable::now(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString() !== $day) {
                        return false;
                    }
                    $stats['profiles_scanned']++;
                    try {
                        // Each profile has its own transaction; never wrap
                        // the whole roster in a transaction.
                        $result = $collector->collect($profile->id);
                        $stats['signals_observed'] += count($result['signal_ids']);
                        $stats['intents_created'] += count($result['delivery_ids']);
                        $stats['blocked_events_created'] += count($result['blocked_event_ids']);
                    } catch (Throwable $exception) {
                        $stats['errors']++;
                        Log::warning('maintenance_reminder_collection_error', [
                            'profile_id' => $profile->id, 'exception_type' => $exception::class,
                        ]);
                    }
                }

                return true;
            });
    }

    private function handoff(QueuePreventiveReminder $handoff, array &$stats): void
    {
        // Includes committed intents left by a prior interrupted run,
        // including older days and inactive assets. The worker, not the
        // scan, determines whether a pending delivery is still relevant.
        $day = CarbonImmutable::now(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();
        $query = MaintenanceReminderDelivery::query()->where('scheduled_for', '<=', $day)
            ->whereDoesntHave('events');
        $upper = (clone $query)->max('id');
        if ($upper === null) {
            return;
        }
        $query->where('id', '<=', $upper)->select('id')
            ->chunkById(self::CHUNK_SIZE, function ($deliveries) use ($handoff, &$stats): bool {
                foreach ($deliveries as $delivery) {
                    if (! self::enabled()) {
                        return false;
                    }
                    $stats['handoffs_requested']++;
                    try {
                        $status = $handoff->request($delivery->id);
                        if ($status === 'queued') {
                            $stats['handoffs_queued']++;
                        } elseif ($status === 'deferred_until_commit') {
                            // Not a claim that an event/job was committed.
                            $stats['handoffs_deferred']++;
                        }
                    } catch (Throwable $exception) {
                        $stats['errors']++;
                        Log::warning('maintenance_reminder_handoff_error', [
                            'delivery_id' => $delivery->id, 'exception_type' => $exception::class,
                        ]);
                    }
                }

                return true;
            });
    }

    private function recover(QueuePreventiveReminder $handoff, array &$stats): void
    {
        $at = CarbonImmutable::now('UTC')->startOfSecond();
        $query = MaintenanceReminderDelivery::query()
            ->where('scheduled_for', '<=', $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString())
            ->whereHas('events', fn ($events) => $events->where('event', 'queued'))
            ->whereDoesntHave('events', fn ($events) => $events->where('terminal_slot', 1))
            ->whereDoesntHave('events', fn ($events) => $events->where('created_at', '>', $at->subSeconds(900)));
        $upper = (clone $query)->max('id');
        if ($upper === null) {
            return;
        }
        $query->where('id', '<=', $upper)->select('id')->chunkById(self::CHUNK_SIZE, function ($rows) use ($handoff, &$stats): bool {
            foreach ($rows as $row) {
                if (! self::enabled() || config('maintenance.preventive_reminders.orphan_recovery_enabled') !== true) {
                    return false;
                }
                try {
                    $status = $handoff->recover($row->id);
                    if ($status === 'recovered') {
                        $stats['orphan_recovered']++;
                    } elseif (in_array($status, ['transport_failed', 'failure_store_unavailable', 'recovery_exhausted', 'not_recoverable'], true)) {
                        $stats['orphan_review']++;
                    } elseif ($status === 'deferred_until_commit') {
                        $stats['orphan_deferred']++;
                    }
                } catch (Throwable $exception) {
                    $stats['errors']++;
                    Log::warning('maintenance_reminder_orphan_recovery_error', [
                        'delivery_id' => $row->id, 'exception_type' => $exception::class,
                    ]);
                }
            }

            return true;
        });
    }
}
