<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\RegisterOpeningAsset;
use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Domain\Maintenance\Queries\ListOpeningAssetCandidates;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceOpeningAssetController extends Controller
{
    public function candidates(Request $request, RegisterOpeningAsset $action, ListOpeningAssetCandidates $query): JsonResponse
    {
        $action->authorize($request->user());
        $filters = $request->validate([
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $allowed = $scope->requireIds($request->user());
        $builder = $query->query($allowed);
        if (isset($filters['company_id'])) {
            $scope->requireCompany($request->user(), (int) $filters['company_id']);
            $builder->where('sa.company_id', $filters['company_id']);
        }
        if (isset($filters['search'])) {
            $search = trim($filters['search']);
            $builder->where(function ($q) use ($search): void {
                $q->where('oa.asset_code', 'like', '%'.$search.'%')
                    ->orWhere('i.name', 'like', '%'.$search.'%')
                    ->orWhere('oa.serial_number', 'like', '%'.$search.'%');
            });
        }
        $page = $builder->orderBy('oa.id')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->items(), meta: ['pagination' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(Request $request, RegisterOpeningAsset $action): JsonResponse
    {
        $action->authorize($request->user());
        $rules = [
            'method' => ['required', Rule::in(['manual', 'inventory'])],
            'company_id' => ['required', 'integer', 'min:1'],
            'office_asset_id' => ['required_if:method,inventory', 'prohibited_unless:method,inventory', 'integer', 'min:1'],
            'legacy_reference' => ['required_if:method,manual', 'prohibited_unless:method,manual', 'nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/'],
            'asset_name' => ['required', 'string', 'min:2', 'max:200'],
            'asset_type' => ['required', Rule::in(['vehicle', 'heavy_equipment', 'office_equipment', 'building', 'facility'])],
            'serial_number' => ['prohibited_unless:method,manual', 'nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'acquired_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
        foreach (array_keys($request->all()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Field tidak didukung.']]);
            }
        }
        $data = $request->validate($rules);

        try {
            $result = $action->execute($data, $request->user());

            return ApiResponse::success($result['data'],
                $result['replayed'] ? 'Registrasi lama dikembalikan.' : 'Aset existing berhasil diregistrasi.',
                $result['replayed'] ? 200 : 201);
        } catch (AssetRegistrationConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }
}
