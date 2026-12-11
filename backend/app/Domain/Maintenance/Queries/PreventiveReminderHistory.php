<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use Illuminate\Database\Eloquent\Builder;

/** Read-only ledger projection, not a live due or delivery verification. */
final class PreventiveReminderHistory
{
    public const KINDS = ['service', 'document_expiry', 'document_check'];
    public const STAGES = ['due_soon', 'due', 'overdue', 'expiring_soon', 'expires_today', 'expired'];
    public const STATUSES = ['pending', 'queued', 'attempt_started', 'retryable_failure', 'sent', 'failed', 'suppressed'];

    // Terminal outcome wins even if an inconsistent later event exists.
    // One SQL expression for both projection and exact filter, no per-row
    // event query. No dynamic SQL supplied by clients.
    private const STATUS_SQL = "COALESCE((SELECT e.event FROM maintenance_reminder_events AS e
        WHERE e.delivery_id = maintenance_reminder_deliveries.id
        ORDER BY CASE WHEN e.terminal_slot = 1 THEN 0 ELSE 1 END, e.id DESC LIMIT 1), 'pending')";

    public function signals(array $filters = []): Builder
    {
        $query = MaintenanceReminderSignal::query()->withCount([
            'deliveries', 'events as blocked_events_count' => fn ($events) => $events->where('event', 'blocked_no_recipient'),
        ]);
        foreach (['owner_company_id', 'vehicle_profile_id', 'kind', 'stage'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['has_blocked_history'])) {
            $predicate = fn ($events) => $events->where('event', 'blocked_no_recipient');
            if ((bool) $filters['has_blocked_history']) {
                $query->whereHas('events', $predicate);
            } else {
                $query->whereDoesntHave('events', $predicate);
            }
        }

        return $query->orderByDesc('id');
    }

    public function deliveries(array $filters = []): Builder
    {
        $query = MaintenanceReminderDelivery::query()->select('maintenance_reminder_deliveries.*')
            ->selectRaw(self::STATUS_SQL.' AS ledger_status')->with('signal:id,kind');
        foreach (['owner_company_id', 'vehicle_profile_id', 'stage', 'signal_id', 'recipient_user_id', 'repeat_slot'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['kind'])) {
            $query->whereHas('signal', fn ($signal) => $signal->where('kind', $filters['kind']));
        }
        if (isset($filters['status'])) {
            $query->whereRaw(self::STATUS_SQL.' = ?', [$filters['status']]);
        }

        return $query->orderByDesc('id');
    }
}
