<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceCompanyScopeMode;
use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Models\User;

final class ResolveMaintenanceCompanyScope
{
    public function allows(User $user, int $companyId): bool
    {
        $actor = User::query()->find($user->id);
        if (! $actor || ! $actor->is_active || ! Company::query()->whereKey($companyId)->exists()) {
            return false;
        }
        $history = $this->modeHistory((int) $actor->id);

        return $history['valid'] && ($actor->hasRole('super_admin', 'web') || $history['mode'] === 'all'
            || $this->history((int) $actor->id, $companyId)['granted']);
    }

    /** Fresh request-local resolution; an empty selected scope never means all. */
    public function companyIds(User $user): array
    {
        $actor = User::query()->find($user->id);
        if (! $actor || ! $actor->is_active) {
            return [];
        }
        $mode = $this->modeHistory((int) $actor->id);
        if (! $mode['valid']) {
            return [];
        }
        $all = $actor->hasRole('super_admin', 'web') || $mode['mode'] === 'all';

        return Company::query()
            ->when(! $all, fn ($query) => $query->whereIn('id', MaintenanceUserCompanyScope::query()->where('user_id', $actor->id)->select('company_id')->distinct()))
            ->orderBy('id')->pluck('id')
            ->filter(fn ($id): bool => $all || $this->history((int) $actor->id, (int) $id)['granted'])
            ->map(fn ($id): int => (int) $id)->values()->all();
    }

    public function modeHistory(int $userId, bool $lock = false): array
    {
        $query = MaintenanceCompanyScopeMode::query()->where('user_id', $userId)->orderBy('sequence_no');
        if ($lock) {
            $query->lockForUpdate();
        }
        $mode = 'selected';
        $sequence = 0;
        $last = null;
        foreach ($query->get() as $event) {
            if ($event->sequence_no !== $sequence + 1 || $event->before_mode !== $mode
                || ! in_array($event->mode, ['all', 'selected'], true) || $event->actor_id === $userId
                || trim($event->reason) === '' || $event->created_at->isFuture()
                || ($last !== null && $event->created_at->lessThan($last))) {
                return ['valid' => false, 'mode' => 'none', 'sequence' => null];
            }
            $mode = $event->mode;
            $sequence++;
            $last = $event->created_at;
        }

        return ['valid' => true, 'mode' => $mode, 'sequence' => $sequence];
    }

    public function effectiveMode(User $user): string
    {
        $fresh = User::query()->find($user->id);
        if (! $fresh || ! $fresh->is_active) {
            return 'none';
        }
        $history = $this->modeHistory((int) $fresh->id);

        return ! $history['valid'] ? 'none' : ($fresh->hasRole('super_admin', 'web') ? 'all' : $history['mode']);
    }

    public function version(int $userId): int
    {
        return MaintenanceCompanyScopeMode::query()->where('user_id', $userId)->count()
            + MaintenanceUserCompanyScope::query()->where('user_id', $userId)->count();
    }

    public function requireCompany(User $actor, int $companyId): void
    {
        abort_unless($this->allows($actor, $companyId), 403);
    }

    /** Unclassified intake is visible to all-company triage only, never a transaction PT wildcard. */
    public function requireRequestCompany(User $actor, ?int $companyId): void
    {
        if ($companyId === null) {
            abort_unless($this->effectiveMode($actor) === 'all', 403);
        } else {
            $this->requireCompany($actor, $companyId);
        }
    }

    /** Validate explicit filters, then return only the effective company scope. */
    public function requireIds(User $actor, ?int $companyId = null): array
    {
        $ids = $this->companyIds($actor);
        abort_if(($ids === [] && $this->effectiveMode($actor) !== 'all') || ($companyId !== null && ! in_array($companyId, $ids, true)), 403);

        return $companyId === null ? $ids : [$companyId];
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
