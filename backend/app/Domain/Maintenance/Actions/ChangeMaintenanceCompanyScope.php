<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class ChangeMaintenanceCompanyScope
{
    public function execute(int $userId, int $companyId, bool $grant, string $reason, string $key, User $actor): array
    {
        $reason = trim($reason);
        $key = strtolower(trim($key));
        if (! Str::isUuid($key) || mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['scope' => 'Alasan atau idempotency key tidak valid.']);
        }
        $hash = hash('sha256', json_encode(['maintenance-scope:v1', $userId, $companyId, $grant, $reason, (int) $actor->id], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly = false) use ($userId, $companyId, $grant, $reason, $key, $actor, $hash): array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire();
            }
            $company = Company::withTrashed()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $users = User::query()->whereIn('id', [$userId, $actor->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $admin = $users->get($actor->id);
            $target = $users->get($userId);
            abort_unless($admin && $admin->is_active && $admin->roles()->where('guard_name', 'web')->exists()
                && $admin->can('maintenance.company-scopes.manage') && (int) $admin->id !== $userId, 403);
            abort_unless($target, 404);
            $history = app(ResolveMaintenanceCompanyScope::class)->history($userId, $companyId, true);
            abort_unless($history['valid'], 409, 'Histori akses PT tidak konsisten.');
            $prior = MaintenanceUserCompanyScope::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $hash), 409, 'Idempotency conflict.');
                return ['event' => $prior, 'replayed' => true];
            }
            abort_if($replayOnly || $history['granted'] === $grant, 409, 'Status akses PT tidak berubah.');
            abort_if($grant && ($company->trashed() || ! $target->is_active), 409, 'PT atau pengguna tidak aktif.');
            $event = new MaintenanceUserCompanyScope();
            $event->forceFill(['user_id' => $userId, 'company_id' => $companyId, 'actor_id' => $admin->id,
                'sequence_no' => $history['sequence'] + 1, 'is_granted' => $grant, 'reason' => $reason,
                'created_at' => now('UTC')->startOfSecond(), 'idempotency_key' => $key, 'fingerprint' => $hash])->save();
            return ['event' => $event->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction(fn () => $write(), 3);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(fn () => $write(true), 3);
        }
    }
}
