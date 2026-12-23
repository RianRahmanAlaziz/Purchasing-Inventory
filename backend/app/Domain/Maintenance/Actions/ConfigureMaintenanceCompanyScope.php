<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceCompanyScopeMode;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ConfigureMaintenanceCompanyScope
{
    public function execute(User $actor, int $userId, array $input): array
    {
        $input = OperationalCalendarInput::validate($input, [
            'mode' => ['required', 'in:all,selected'], 'company_ids' => ['present', 'array', 'max:1000'],
            'company_ids.*' => ['integer', 'min:1', 'distinct'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'version' => ['required', 'integer', 'min:0'], 'idempotency_key' => ['required', 'uuid'],
        ]);
        $mode = $input['mode'];
        $ids = array_map('intval', $input['company_ids'] ?? []);
        sort($ids);
        $reason = trim($input['reason']);
        $key = strtolower($input['idempotency_key']);
        if (mb_strlen($reason) < 5 || ($mode === 'all' && $ids !== [])) {
            throw ValidationException::withMessages(['scope' => 'Isi alasan minimal 5 karakter; mode Seluruh PT tidak menerima daftar PT.']);
        }
        $hash = hash('sha256', json_encode([$actor->id, $userId, $mode, $ids, $reason, $input['version']], JSON_THROW_ON_ERROR));

        $write = function () use ($actor, $userId, $input, $mode, $ids, $reason, $key, $hash): array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            // Match the existing grant action's company-before-user lock order.
            $companies = Company::withTrashed()->orderBy('id')->lockForUpdate()->get();
            $users = User::query()->whereIn('id', [$actor->id, $userId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $admin = $users->get($actor->id);
            $target = $users->get($userId);
            abort_unless($admin && $admin->is_active && $admin->roles()->where('guard_name', 'web')->exists()
                && $admin->can('maintenance.company-scopes.manage') && (int) $admin->id !== $userId, 403);
            abort_unless($target, 404);
            $prior = MaintenanceCompanyScopeMode::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $hash), 409, 'Idempotency conflict.');

                return ['event' => $prior, 'replayed' => true];
            }
            abort_if(! $target->is_active || $target->hasRole('super_admin', 'web'), 409, 'Pengguna nonaktif atau cakupan Super Admin tidak dapat diubah.');
            $scope = app(ResolveMaintenanceCompanyScope::class);
            $history = $scope->modeHistory($userId, true);
            abort_unless($history['valid'] && $scope->version($userId) === (int) $input['version'], 409, 'Akses telah berubah. Muat ulang sebelum menyimpan.');
            $active = $companies->reject(fn ($company): bool => $company->trashed())->modelKeys();
            abort_if(array_diff($ids, $active) !== [], 422, 'PT tidak tersedia atau tidak aktif.');
            if ($mode === 'selected') {
                foreach ($companies as $company) {
                    $selected = $scope->history($userId, (int) $company->id, true);
                    abort_unless($selected['valid'], 409, 'Histori akses PT tidak konsisten.');
                    $grant = in_array((int) $company->id, $ids, true);
                    if ($grant !== $selected['granted']) {
                        app(ChangeMaintenanceCompanyScope::class)->execute($userId, (int) $company->id, $grant, $reason, (string) Str::uuid(), $admin);
                    }
                }
            }
            $event = new MaintenanceCompanyScopeMode;
            $event->forceFill(['user_id' => $userId, 'actor_id' => $admin->id, 'sequence_no' => $history['sequence'] + 1,
                'before_mode' => $history['mode'], 'mode' => $mode, 'reason' => $reason,
                'created_at' => now('UTC')->startOfSecond(), 'idempotency_key' => $key, 'fingerprint' => $hash])->save();

            return ['event' => $event, 'replayed' => false];
        };
        try {
            return DB::transaction($write, 3);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction($write, 3);
        }
    }
}
