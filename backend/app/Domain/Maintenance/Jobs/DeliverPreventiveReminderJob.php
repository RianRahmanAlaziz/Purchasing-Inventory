<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Jobs;

use App\Domain\Maintenance\Actions\DeliverPreventiveReminder;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeliverPreventiveReminderJob implements ShouldQueue
{
    use Queueable;

    public const CONNECTION = 'maintenance_reminders';
    public const QUEUE = 'maintenance-reminders';

    // Transport budget is independent of the durable delivery attempt
    // budget. Releases also count towards Laravel's job attempts.
    public int $tries = 20;
    public int $maxExceptions = 3;
    public int $timeout = 60;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        // Stable routing tag for future outbox reconciliation, no user data.
        return self::class.':'.$this->deliveryId;
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(DeliverPreventiveReminder $action): void
    {
        if (config('maintenance.preventive_reminders.delivery_enabled') !== true) {
            Log::notice('maintenance_reminder_job_deferred', ['delivery_id' => $this->deliveryId, 'reason' => 'disabled']);

            return;
        }
        if (! MaintenanceReminderEvent::query()->where('delivery_id', $this->deliveryId)->where('event', 'queued')->exists()) {
            throw new PreventiveReminderConflict('Histori handoff delivery tidak tersedia.');
        }

        $result = $action->deliverWithRetry($this->deliveryId);
        switch ($result['status']) {
            case 'retryable_failure':
            case 'backoff':
                $retryAt = CarbonImmutable::parse($result['retry_at'], 'UTC');
                $delay = max(1, $retryAt->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp());
                $this->release($delay);

                return;
            case 'sent':
            case 'failed':
            case 'suppressed':
                return;
            case 'disabled':
            case 'not_due':
                // Do not burn transport attempts during a pause or before
                // the due date. Durable intent remains for D3 recovery.
                Log::notice('maintenance_reminder_job_deferred', ['delivery_id' => $this->deliveryId, 'reason' => $result['status']]);

                return;
            default:
                throw new PreventiveReminderConflict('Hasil delivery tidak dikenal.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Exhausted transport attempts do not prove a delivery failure.
        // Do not write a false terminal outcome or adopt an inbox row.
        // Laravel's configured failed_jobs provider retains job diagnostics.
        Log::warning('maintenance_reminder_transport_failed', [
            'delivery_id' => $this->deliveryId,
            'exception_type' => $exception === null ? null : $exception::class,
        ]);
    }
}
