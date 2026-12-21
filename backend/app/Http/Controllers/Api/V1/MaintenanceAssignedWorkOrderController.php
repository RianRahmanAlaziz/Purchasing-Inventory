<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\VisibleAssignedMaintenanceWorkOrders;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MaintenanceWorkOrderResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MaintenanceAssignedWorkOrderController extends Controller
{
    public function index(Request $request, VisibleAssignedMaintenanceWorkOrders $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $visibility): JsonResponse {
            $actor = $this->freshActor($request);
            $query = $visibility->query($actor);
            $rules = [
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
            // No count of unverified candidates. Validate all returned rows,
            // and the lookahead used for has_more, before exposing the page.
            $perPage = (int) ($filters['per_page'] ?? 15);
            $page = (int) ($filters['page'] ?? 1);
            $rows = $query->orderByDesc('created_at')->orderByDesc('id')
                ->offset(($page - 1) * $perPage)->limit($perPage + 1)->get();
            $data = [];
            foreach ($rows as $row) {
                $item = $this->project($request, $row, $actor, false);
                if ($item === null) {
                    return ApiResponse::error('Daftar penugasan tidak dapat diverifikasi.', 409)
                        ->header('Cache-Control', 'private, no-store');
                }
                $data[] = $item;
            }

            return ApiResponse::success(
                data: array_slice($data, 0, $perPage),
                message: 'Daftar Work Order penugasan berhasil diambil.',
                meta: ['pagination' => [
                    'current_page' => $page, 'per_page' => $perPage, 'has_more' => count($data) > $perPage,
                ]],
            )->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    public function show(Request $request, string $maintenanceWorkOrder, VisibleAssignedMaintenanceWorkOrders $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $maintenanceWorkOrder, $visibility): JsonResponse {
            $actor = $this->freshActor($request);
            $query = $visibility->query($actor);
            if ($request->all() !== []) {
                throw ValidationException::withMessages(['input' => ['Endpoint tidak menerima parameter tambahan.']]);
            }
            $row = $query->find($maintenanceWorkOrder);
            abort_if($row === null, 404);
            $data = $this->project($request, $row, $actor, true);
            abort_if($data === null, 404);

            return ApiResponse::success(
                data: $data,
                message: 'Detail Work Order penugasan berhasil diambil.',
            )->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    private function project(Request $request, MaintenanceWorkOrder $row, User $actor, bool $detail): ?array
    {
        // The existing explicit resource validates both ledgers. Never treat
        // a raw assignment row, cached status, or creator ID as entitlement.
        $data = (new MaintenanceWorkOrderResource($row, detail: $detail))->toArray($request);
        if (! in_array($data['status'], VisibleAssignedMaintenanceWorkOrders::ACTIVE_STATUSES, true)
            || $data['assignee_id'] !== (int) $actor->id) {
            return null;
        }
        // An assigned WO is not permission to view the original request.
        unset($data['request_id']);

        return $data;
    }

    private function freshActor(Request $request): User
    {
        $actor = User::query()->sharedLock()->find($request->user()->id);
        abort_if($actor === null, 403);

        return $actor;
    }
}
