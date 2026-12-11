<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Notifications\PreventiveReminderNotification;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Personal historical inbox, not current reminder eligibility. */
final class PreventiveReminderInbox
{
    private function ledger(Builder $query): void
    {
        $query->from('maintenance_reminder_events as e')
            ->join('maintenance_reminder_deliveries as d', 'd.id', '=', 'e.delivery_id')
            ->whereColumn('e.notification_id', 'notifications.id')
            ->whereColumn('e.signal_id', 'd.signal_id')
            ->whereColumn('d.recipient_user_id', 'notifications.notifiable_id')
            ->where('e.event', 'sent')->where('e.terminal_slot', 1)
            ->where('d.channel', 'in_app');
    }

    public function owned(User $user): Builder
    {
        return DB::table('notifications')
            ->where('notifications.notifiable_type', $user->getMorphClass())
            ->where('notifications.notifiable_id', $user->id)
            ->where('notifications.type', PreventiveReminderNotification::TYPE)
            ->whereExists(fn (Builder $q) => $this->ledger($q));
    }

    public function rows(User $user): Builder
    {
        // Derive IDs, kind and stage from the immutable ledger, not arbitrary
        // stored JSON. notification_id is unique on the event table.
        return $this->owned($user)
            ->join('maintenance_reminder_events as e', 'e.notification_id', '=', 'notifications.id')
            ->join('maintenance_reminder_deliveries as d', 'd.id', '=', 'e.delivery_id')
            ->join('maintenance_reminder_signals as s', 's.id', '=', 'd.signal_id')
            ->select([
                'notifications.id', 'notifications.data', 'notifications.read_at', 'notifications.created_at',
                'd.id as delivery_id', 'd.signal_id', 'd.owner_company_id', 'd.vehicle_profile_id',
                'd.stage', 'd.repeat_slot', 's.asset_id', 's.kind',
            ])->orderByDesc('notifications.created_at')->orderByDesc('notifications.id');
    }
}
