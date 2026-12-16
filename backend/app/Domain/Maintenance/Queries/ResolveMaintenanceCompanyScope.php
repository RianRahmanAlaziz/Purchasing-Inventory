<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Domain\Company\Models\Company;
use App\Models\User;

final class ResolveMaintenanceCompanyScope
{
    public function allows(User $user, int $companyId): bool
    {
        return User::query()->whereKey($user->id)->where('is_active', true)->exists()
            && Company::query()->whereKey($companyId)->exists()
            && $this->history((int) $user->id, $companyId)['granted'];
    }

    public function history(int $userId, int $companyId, bool $lock = false): array
    {
        $query = MaintenanceUserCompanyScope::query()->where('user_id', $userId)
            ->where('company_id', $companyId)->orderBy('sequence_no');
        if ($lock) {
            $query->lockForUpdate();
        }
        $sequence = 0;
        $granted = false;
        $last = null;
        foreach ($query->get() as $event) {
            if ($event->sequence_no !== $sequence + 1 || $event->is_granted === $granted
                || (int) $event->actor_id === $userId || trim($event->reason) === ''
                || $event->created_at->isFuture() || ($last !== null && $event->created_at->lessThan($last))) {
                return ['valid' => false, 'granted' => false, 'sequence' => null];
            }
            $sequence++;
            $granted = $event->is_granted;
            $last = $event->created_at;
        }
        return ['valid' => true, 'granted' => $granted, 'sequence' => $sequence];
    }
}
