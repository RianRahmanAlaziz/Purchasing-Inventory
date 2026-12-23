<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\ConfigureMaintenanceCompanyScope;
use App\Domain\Maintenance\Models\MaintenanceCompanyScopeMode;
use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class MaintenanceCompanyScopeController extends Controller
{
    public function show(Request $request, User $user, ResolveMaintenanceCompanyScope $scope): JsonResponse
    {
        return DB::transaction(function () use ($request, $user, $scope): JsonResponse {
            $user = User::query()->sharedLock()->findOrFail($user->id);
            $actor = $request->user()->fresh();
            abort_unless($actor && $actor->is_active && $actor->roles()->where('guard_name', 'web')->exists()
                && $actor->can('maintenance.company-scopes.manage'), 403);
            abort_unless($request->all() === [], 422);
            $history = $scope->modeHistory((int) $user->id);
            $companies = Company::query()->orderBy('name')->get(['id', 'name']);
            $selected = $companies->filter(fn ($company): bool => $scope->history((int) $user->id, (int) $company->id)['granted'])->modelKeys();

            return ApiResponse::success([
                'mode' => $user->hasRole('super_admin', 'web') ? 'all' : $history['mode'],
                'version' => $scope->version((int) $user->id),
                'company_ids' => $selected,
                'effective_company_ids' => $scope->companyIds($user),
                'companies' => $companies,
                'editable' => $history['valid'] && $user->is_active && ! $user->hasRole('super_admin', 'web') && $actor->id !== $user->id,
                'history' => MaintenanceCompanyScopeMode::query()->where('user_id', $user->id)->orderByDesc('sequence_no')->limit(30)->get(),
                'company_history' => MaintenanceUserCompanyScope::query()->where('user_id', $user->id)->orderByDesc('id')->limit(30)->get(),
            ])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function update(Request $request, User $user, ConfigureMaintenanceCompanyScope $action): JsonResponse
    {
        $input = $request->validate([
            'mode' => ['required', Rule::in(['all', 'selected'])],
            'company_ids' => ['present', 'array', 'max:1000'],
            'company_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'version' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        abort_unless(array_diff(array_keys($request->all()), array_keys($input)) === [], 422);
        $result = $action->execute($request->user(), (int) $user->id, $input);

        return ApiResponse::success($result)->header('Cache-Control', 'private, no-store');
    }
}
