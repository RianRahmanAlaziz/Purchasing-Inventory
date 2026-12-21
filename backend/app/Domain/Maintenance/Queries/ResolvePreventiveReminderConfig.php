<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use Carbon\CarbonImmutable;

/** Internal configuration selection; no dispatch, recipient grant or API serialization. */
final class ResolvePreventiveReminderConfig
{
    /** @return array{status:string,reason_code:string,version:?MaintenanceReminderConfigVersion} */
    public function resolve(int $companyId, CarbonImmutable $asOf): array
    {
        $day = $asOf->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();
        $version = MaintenanceReminderConfigVersion::query()->where('company_id', $companyId)
            ->where('effective_from', '<=', $day)->orderByDesc('effective_from')
            ->with('gaRecipients')->first();
        if ($version === null) {
            return ['status' => 'missing', 'reason_code' => 'effective_config_missing', 'version' => null];
        }
        // Do not silently fall back from malformed newer history.
        if ($version->published_at->greaterThan($asOf)
            || $version->published_at->copy()->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString()
                >= $version->effective_from->toDateString()
            || $version->channel !== MaintenanceReminderConfigVersion::CHANNEL
            || $version->timezone !== MaintenanceReminderConfigVersion::TIMEZONE
            || $version->scan_time !== MaintenanceReminderConfigVersion::SCAN_TIME
            || $version->repeat_days !== MaintenanceReminderConfigVersion::REPEAT_DAYS
            || $version->max_attempts < 1 || $version->max_attempts > 10
            || trim($version->reason) === ''
            || ($version->enabled && $version->gaRecipients->isEmpty())) {
            return ['status' => 'invalid', 'reason_code' => 'effective_config_unreliable', 'version' => $version];
        }

        return [
            'status' => $version->enabled ? 'enabled' : 'disabled',
            'reason_code' => $version->enabled ? 'effective_config_enabled' : 'effective_config_disabled',
            'version' => $version,
        ];
    }
}
