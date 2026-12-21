<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Queries\VisibleMaintenanceWorkOrders;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MaintenanceWorkOrderResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MaintenanceWorkOrderController extends Controller
{
    public function index(Request $request, VisibleMaintenanceWorkOrders $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $visibility): JsonResponse {
            $query = $visibility->query($this->freshActor($request));
            $rules = [
                'work_order_no' => ['sometimes', 'required', 'string', 'max:80'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ];
            $input = $request->query();
            foreach (array_keys($request->all()) as $field) {
                if (! array_key_exists($field, $rules)) {
                    throw ValidationException::withMessages([$field => ['Filter tidak didukung.']]);
                }
            }
            if ($request->all() !== $input) {
                throw ValidationException::withMessages(['input' => ['Gunakan query parameter.']]);
            }

            $filters = Validator::make($input, $rules)->validate();
            if (isset($filters['work_order_no'])) {
                $query->where('work_order_no', $filters['work_order_no']);
            }
            $page = $query->orderByDesc('created_at')->orderByDesc('id')
                ->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
            $data = $page->getCollection()->map(
                fn ($row): array => (new MaintenanceWorkOrderResource($row))->toArray($request)
            )->values()->all();

            return ApiResponse::success(
                data: $data,
                message: 'Daftar Work Order berhasil diambil.',
                meta: ['pagination' => [
                    'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(), 'total' => $page->total(),
                ]],
            )->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    public function show(Request $request, string $maintenanceWorkOrder, VisibleMaintenanceWorkOrders $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $maintenanceWorkOrder, $visibility): JsonResponse {
            $actor = $this->freshActor($request);
            $query = $visibility->query($actor);
            if ($request->all() !== []) {
                throw ValidationException::withMessages(['input' => ['Endpoint tidak menerima parameter tambahan.']]);
            }
            $row = $query->find($maintenanceWorkOrder);
            abort_if($row === null, 404);
            Gate::forUser($actor)->authorize('view', $row);

            return ApiResponse::success(
                data: (new MaintenanceWorkOrderResource($row, detail: true))->toArray($request),
                message: 'Detail Work Order berhasil diambil.',
            )->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    private function freshActor(Request $request): User
    {
        $actor = User::query()->sharedLock()->find($request->user()->id);
        abort_if($actor === null, 403);

        return $actor;
    }
}
