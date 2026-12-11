<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;

/** Explicit administrative history allowlists; no inbox payload or storage metadata. */
final class MaintenancePreventiveReminderData
{
    public static function config(MaintenanceReminderConfigVersion $row): array
    {
        return [
            'id' => $row->id, 'company_id' => $row->company_id,
            'effective_from' => $row->effective_from->toDateString(), 'enabled' => $row->enabled,
            'channel' => $row->channel, 'timezone' => $row->timezone, 'scan_time' => $row->scan_time,
            'repeat_days' => $row->repeat_days, 'max_attempts' => $row->max_attempts,
            'ga_user_ids' => $row->gaRecipients->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'published_by' => $row->published_by, 'published_at' => $row->published_at->copy()->utc()->toIso8601String(),
            'reason' => $row->reason,
        ];
    }

    public static function signal(MaintenanceReminderSignal $row): array
    {
        return [
            'id' => $row->id, 'owner_company_id' => $row->owner_company_id,
            'asset_id' => $row->asset_id, 'vehicle_profile_id' => $row->vehicle_profile_id,
            'kind' => $row->kind, 'stage' => $row->stage,
            'plan_id' => $row->plan_id, 'cycle_id' => $row->cycle_id,
            'requirement_id' => $row->requirement_id, 'document_version_id' => $row->document_version_id,
            'check_id' => $row->check_id, 'as_of_date' => $row->as_of_date->toDateString(),
            'created_at' => $row->created_at->copy()->utc()->toIso8601String(),
            'deliveries_count' => (int) $row->deliveries_count,
            'blocked_events_count' => (int) $row->blocked_events_count,
        ];
    }

    public static function delivery(MaintenanceReminderDelivery $row): array
    {
        return [
            'id' => $row->id, 'signal_id' => $row->signal_id,
            'owner_company_id' => $row->owner_company_id, 'vehicle_profile_id' => $row->vehicle_profile_id,
            'kind' => $row->signal->kind, 'stage' => $row->stage,
            'config_version_id' => $row->config_version_id, 'recipient_user_id' => $row->recipient_user_id,
            'ga_user_id' => $row->ga_user_id, 'pic_assignment_id' => $row->pic_assignment_id,
            'channel' => $row->channel, 'repeat_slot' => $row->repeat_slot,
            'scheduled_for' => $row->scheduled_for->toDateString(),
            'created_at' => $row->created_at->copy()->utc()->toIso8601String(),
            'status' => $row->ledger_status,
        ];
    }

    public static function event(MaintenanceReminderEvent $row): array
    {
        return [
            'id' => $row->id, 'signal_id' => $row->signal_id, 'delivery_id' => $row->delivery_id,
            'event' => $row->event, 'attempt_no' => $row->attempt_no,
            'blocked_day' => $row->blocked_day?->toDateString(),
            'reason_code' => $row->reason_code,
            'created_at' => $row->created_at->copy()->utc()->toIso8601String(),
        ];
    }
}
