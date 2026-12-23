<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/** Internal read under the caller's Asset/Profile/Company locks. */
final class ResolvePreventiveReminderRecipients
{
    /** @return array<int,array{recipient_user_id:int,ga_user_id:?int,pic_assignment_id:?int}> */
    public function resolve(MaintenanceVehicleProfile $profile, MaintenanceReminderConfigVersion $config, CarbonImmutable $asOf): array
    {
        if (! $profile->asset->is_active || ! $config->enabled
            || (int) $config->company_id !== (int) $profile->asset->company_id) {
            return [];
        }
        $day = $asOf->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString();
        $sources = [];
        foreach ($config->gaRecipients()->orderBy('user_id')->get() as $ga) {
            $id = (int) $ga->user_id;
            $sources[$id] = ['recipient_user_id' => $id, 'ga_user_id' => $id, 'pic_assignment_id' => null];
        }

        // Latest effective assignment, including an explicit removal.
        // Never fall back to a prior PIC if the latest is invalid/inactive.
        $pic = $profile->picAssignments()->where('effective_from', '<=', $day)->first();
        if ($pic !== null && $pic->user_id !== null && $pic->created_at !== null
            && $pic->created_at->lessThanOrEqualTo($asOf)
            && $pic->created_at->copy()->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString()
                < $pic->effective_from->toDateString()) {
            $id = (int) $pic->user_id;
            $sources[$id] ??= ['recipient_user_id' => $id, 'ga_user_id' => null, 'pic_assignment_id' => null];
            $sources[$id]['pic_assignment_id'] = (int) $pic->id;
        }

        ksort($sources, SORT_NUMERIC);
        $users = User::query()->whereIn('id', array_keys($sources))->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ($sources as $id => $source) {
            $user = $users->get($id);
            if ($user === null || ! app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $config->company_id) || ! Gate::forUser($user)->allows('receivePreventiveReminders', MaintenanceVehicleProfile::class)) {
                unset($sources[$id]);
            }
        }

        return $sources;
    }
}
