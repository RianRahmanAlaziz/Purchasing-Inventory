<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Queries\VisibleMaintenanceRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\StoreMaintenanceRequest;
use App\Http\Resources\Api\V1\MaintenanceRequestReceiptResource;
use App\Http\Resources\Api\V1\MaintenanceRequestResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MaintenanceRequestController extends Controller
{
    public function index(
        Request $request,
        VisibleMaintenanceRequests $visibility,
    ): JsonResponse {
        return DB::transaction(function () use (
            $request,
            $visibility
        ): JsonResponse {
            $actor = $this->freshActor($request);

            $query = $visibility->query($actor);

            $rules = [
                'request_no' => [
                    'sometimes',
                    'string',
                    'max:100',
                ],
                'page' => [
                    'sometimes',
                    'integer',
                    'between:1,100000',
                ],
                'per_page' => [
                    'sometimes',
                    'integer',
                    'between:1,100',
                ],
            ];

            $input = $request->query();

            foreach (array_keys($request->all()) as $field) {
                if (! array_key_exists($field, $rules)) {
                    throw ValidationException::withMessages([
                        $field => [
                            'Filter tidak didukung.',
                        ],
                    ]);
                }
            }

            if ($request->all() !== $input) {
                throw ValidationException::withMessages([
                    'input' => [
                        'Gunakan query parameter.',
                    ],
                ]);
            }

            $filters = Validator::make(
                $input,
                $rules
            )->validate();

            if (isset($filters['request_no'])) {
                $query->where(
                    'request_no',
                    $filters['request_no']
                );
            }

            $page = $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(
                    (int) ($filters['per_page'] ?? 15),
                    ['*'],
                    'page',
                    (int) ($filters['page'] ?? 1),
                );

            $data = $page->getCollection()
                ->map(
                    fn($row): array => (new MaintenanceRequestResource($row))
                        ->toArray($request)
                )
                ->values()
                ->all();

            return ApiResponse::success(
                data: $data,
                message: 'Daftar pengajuan berhasil diambil.',
                meta: [
                    'pagination' => [
                        'current_page' => $page->currentPage(),
                        'last_page' => $page->lastPage(),
                        'per_page' => $page->perPage(),
                        'total' => $page->total(),
                    ],
                ],
            )->header(
                'Cache-Control',
                'private, no-store'
            );
        }, attempts: 3);
    }

    public function show(
        Request $request,
        string $maintenanceRequest,
        VisibleMaintenanceRequests $visibility,
    ): JsonResponse {
        return DB::transaction(function () use (
            $request,
            $maintenanceRequest,
            $visibility
        ): JsonResponse {
            $actor = $this->freshActor($request);

            $query = $visibility->query($actor);

            if ($request->all() !== []) {
                throw ValidationException::withMessages([
                    'input' => [
                        'Endpoint tidak menerima parameter tambahan.',
                    ],
                ]);
            }

            $row = $query->find($maintenanceRequest);

            abort_if($row === null, 404);

            Gate::forUser($actor)->authorize(
                'view',
                $row
            );

            return ApiResponse::success(
                data: (new MaintenanceRequestResource($row))
                    ->toArray($request),
                message: 'Detail pengajuan berhasil diambil.',
            )->header(
                'Cache-Control',
                'private, no-store'
            );
        }, attempts: 3);
    }

    public function store(
        StoreMaintenanceRequest $request,
        CreateLocalMaintenanceRequest $action,
    ): JsonResponse {
        try {
            $result = $action->create(
                $request->validated(),
                $request->user(),
            );
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                409,
            );
        }

        $replayed = $result['replayed'];

        return ApiResponse::success(
            data: (
                new MaintenanceRequestReceiptResource(
                    $result['row']
                )
            )->toArray($request),
            message: $replayed
                ? 'Pengajuan sebelumnya berhasil ditemukan.'
                : 'Pengajuan maintenance berhasil dibuat.',
            status: $replayed ? 200 : 201,
            meta: [
                'replayed' => $replayed,
            ],
        );
    }

    private function freshActor(Request $request): User
    {
        $actor = User::query()
            ->sharedLock()
            ->find($request->user()->id);

        abort_if($actor === null, 403);

        return $actor;
    }
}
