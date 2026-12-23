<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Domain\Maintenance\Queries\VisibleMaintenanceRequests;
use App\Domain\Maintenance\Queries\VisibleMaintenanceWorkOrders;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MaintenanceActivityHistoryController extends Controller
{
    public function requestHistory(Request $request, string $maintenanceRequest, VisibleMaintenanceRequests $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $maintenanceRequest, $visibility): JsonResponse {
            $actor = $this->freshActor($request);
            $gate = Gate::forUser($actor);
            $gate->authorize('viewHistory', MaintenanceRequest::class);
            $filters = $this->filters($request);
            $row = $visibility->query($actor)->findOrFail($maintenanceRequest);
            $gate->authorize('view', $row);

            $state = app(ResolveMaintenanceRequestState::class)->resolve($row, CarbonImmutable::now('UTC'));
            if ($state['status'] === 'unknown') {
                return $this->inconsistent();
            }
            $companyId = $state['reviewed_company_id'] ?? $row->reported_company_id;
            app(ResolveMaintenanceCompanyScope::class)->requireRequestCompany($actor, $companyId === null ? null : (int) $companyId);
            // Request audit does not grant Work Order access. Mask its ID
            // unless the actor already holds full WO read scope.
            $showWorkOrder = $gate->allows('viewAny', MaintenanceWorkOrder::class);

            return $this->page($row->transitions(), $filters, static fn ($event): array => [
                'sequence_no' => $event->sequence_no,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'actor_id' => (int) $event->actor_id,
                'reason' => $event->reason,
                'resolution_note' => $event->resolution_note,
                'reviewed_asset_id' => $event->reviewed_asset_id === null ? null : (int) $event->reviewed_asset_id,
                'reviewed_company_id' => $event->reviewed_company_id === null ? null : (int) $event->reviewed_company_id,
                'work_order_id' => $showWorkOrder && $event->work_order_id !== null ? (int) $event->work_order_id : null,
                'created_at' => $event->created_at->toISOString(),
            ], [
                'request_id' => (int) $row->id,
                'initial_status' => 'requested',
                'created_by' => (int) $row->recorded_by,
                'created_at' => $row->created_at->toISOString(),
                'status' => $state['status'],
                'sequence_no' => $state['sequence_no'],
            ]);
        }, attempts: 3);
    }

    public function workOrderHistory(Request $request, string $maintenanceWorkOrder, VisibleMaintenanceWorkOrders $visibility): JsonResponse
    {
        return DB::transaction(function () use ($request, $maintenanceWorkOrder, $visibility): JsonResponse {
            $actor = $this->freshActor($request);
            $gate = Gate::forUser($actor);
            $gate->authorize('viewHistory', MaintenanceWorkOrder::class);
            $filters = $this->filters($request);
            $wo = $visibility->query($actor)->findOrFail($maintenanceWorkOrder);
            $gate->authorize('view', $wo);

            $at = CarbonImmutable::now('UTC');
            $parent = $wo->request()->first();
            if ($parent === null || $parent->source_system !== 'local'
                || $parent->requester_id === null || (int) $parent->requester_id !== (int) $parent->recorded_by
                || app(ResolveMaintenanceRequestState::class)->resolve($parent, $at)['status'] === 'unknown') {
                return $this->inconsistent();
            }
            $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at);
            if ($state['status'] === 'unknown') {
                return $this->inconsistent();
            }

            return $this->page($wo->events(), $filters, static fn ($event): array => [
                'sequence_no' => $event->sequence_no,
                'event_type' => $event->event_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'actor_id' => (int) $event->actor_id,
                'assignee_id' => $event->assignee_id === null ? null : (int) $event->assignee_id,
                'planned_at' => $event->planned_at?->toISOString(),
                'execution_mode' => $event->execution_mode,
                'reason' => $event->reason,
                'actual_work' => $event->actual_work,
                'work_result' => $event->work_result,
                'created_at' => $event->created_at->toISOString(),
            ], [
                'work_order_id' => (int) $wo->id,
                'request_id' => (int) $parent->id,
                'initial_status' => 'draft',
                'created_by' => (int) $wo->created_by,
                'created_at' => $wo->created_at->toISOString(),
                'status' => $state['status'],
                'sequence_no' => $state['sequence_no'],
            ]);
        }, attempts: 3);
    }

    private function freshActor(Request $request): User
    {
        $actor = User::query()->sharedLock()->find($request->user()->id);
        abort_if($actor === null, 403);

        return $actor;
    }

    private function filters(Request $request): array
    {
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

        return Validator::make($input, $rules)->validate();
    }

    private function page(HasMany $history, array $filters, callable $map, array $subject): JsonResponse
    {
        $page = $history->reorder('sequence_no', 'asc')->paginate(
            (int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1)
        );

        return ApiResponse::success(
            data: $page->getCollection()->map($map)->values()->all(),
            message: 'Histori maintenance berhasil diambil.',
            meta: ['subject' => $subject, 'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ]],
        )->header('Cache-Control', 'private, no-store');
    }

    private function inconsistent(): JsonResponse
    {
        return ApiResponse::error('Histori maintenance tidak konsisten.', 409)
            ->header('Cache-Control', 'private, no-store');
    }
}
