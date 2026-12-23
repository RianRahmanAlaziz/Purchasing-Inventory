<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Actions\AuthorizeMaintenanceWorkOrderPart;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenancePartHistory;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class MaintenanceWorkOrderPartController extends Controller
{
    public function store(Request $request, string $maintenanceWorkOrder, AuthorizeMaintenanceWorkOrderPart $action): JsonResponse
    {
        Gate::authorize('planPart', MaintenanceWorkOrder::class);
        $data = $this->input($request, true);
        try {
            $result = $action->execute((int) $maintenanceWorkOrder, $data['item_id'], $data['quantity'],
                $data['expected_sequence_no'], $data['reason'], $data['idempotency_key'], $request->user());

            return ApiResponse::success($this->part($result['part']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (StockConflictException $e) {
            return $this->conflict($e);
        }
    }

    public function issue(Request $request, string $maintenanceWorkOrder, string $part, StockService $stock): JsonResponse
    {
        Gate::authorize('issuePart', MaintenanceWorkOrder::class);
        $data = $this->input($request, false);
        try {
            $result = $stock->issueMaintenancePart((int) $part, $data['quantity'], $data['expected_sequence_no'],
                $data['reason'], (int) $request->user()->id, $data['idempotency_key'], expectedWorkOrderId: (int) $maintenanceWorkOrder);

            return ApiResponse::success($this->receipt($result['issue'], $result['movement']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (StockConflictException $e) {
            return $this->conflict($e);
        }
    }

    public function returnPart(Request $request, string $maintenanceWorkOrder, string $part, StockService $stock): JsonResponse
    {
        Gate::authorize('returnPart', MaintenanceWorkOrder::class);
        $data = $this->input($request, false, true);
        try {
            $result = $stock->returnMaintenancePart((int) $part, $data['original_issue_id'], $data['quantity'],
                $data['expected_sequence_no'], $data['reason'], (int) $request->user()->id, $data['idempotency_key'],
                expectedWorkOrderId: (int) $maintenanceWorkOrder);

            return ApiResponse::success($this->receipt($result['issue'], $result['movement']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (StockConflictException $e) {
            return $this->conflict($e);
        }
    }

    public function index(Request $request, string $maintenanceWorkOrder, ResolveMaintenancePartHistory $history): JsonResponse
    {
        return $this->read($request, $maintenanceWorkOrder, null, $history);
    }

    public function transactions(Request $request, string $maintenanceWorkOrder, string $part, ResolveMaintenancePartHistory $history): JsonResponse
    {
        return $this->read($request, $maintenanceWorkOrder, $part, $history);
    }

    private function read(Request $request, string $id, ?string $partId, ResolveMaintenancePartHistory $history): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $id, $partId, $history): JsonResponse {
                $actor = User::query()->sharedLock()->find($request->user()->id);
                abort_if($actor === null, 403);
                $gate = Gate::forUser($actor);
                $gate->authorize('viewParts', MaintenanceWorkOrder::class);
                $filters = OperationalCalendarInput::validate($request->query(), [
                    'page' => ['sometimes', 'integer', 'between:1,100000'],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ]);
                if ($request->all() !== $request->query()) {
                    throw ValidationException::withMessages(['input' => ['Gunakan query parameter.']]);
                }
                $wo = MaintenanceWorkOrder::query()->findOrFail($id);
                $parent = $wo->request()->first();
                $at = CarbonImmutable::now('UTC');
                $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at);
                $global = $gate->allows('viewAny', MaintenanceWorkOrder::class)
            && app(ResolveMaintenanceCompanyScope::class)->allows($actor, (int) $wo->company_id);
                if (! $global && (! $gate->allows('viewAssigned', MaintenanceWorkOrder::class) || ! in_array($state['status'], ['assigned', 'in_progress', 'completed'], true)
                    || $state['assignee_id'] !== (int) $actor->id)) {
                    abort(404);
                }
                if ($parent === null || $parent->source_system !== 'local' || $parent->requester_id === null
                    || (int) $parent->requester_id !== (int) $parent->recorded_by || $wo->work_type !== 'corrective'
                    || $state['status'] === 'unknown' || app(ResolveMaintenanceRequestState::class)->resolve($parent, $at)['status'] === 'unknown') {
                    if (! $global) {
                        abort(404);
                    }
                    throw new StockConflictException('Histori Work Order tidak konsisten.');
                }
                $page = (int) ($filters['page'] ?? 1);
                $perPage = (int) ($filters['per_page'] ?? 15);
                if ($partId === null) {
                    $rows = $wo->parts()->paginate($perPage, ['*'], 'page', $page);
                    $data = $rows->getCollection()->map(function ($part) use ($wo, $at, $history, $global): array {
                        $h = $history->resolve($part, $wo, $at);

                        return $this->part($part, $global) + [
                            'qty_issued' => StockDecimal::format($h['issued']),
                            'qty_returned' => StockDecimal::format($h['returned']),
                            'qty_net_issued' => StockDecimal::format($h['net']),
                            'qty_remaining' => StockDecimal::format($h['limit'] - $h['net']),
                        ];
                    })->values()->all();
                    $total = $rows->total();
                } else {
                    $part = $wo->parts()->findOrFail($partId);
                    $h = $history->resolve($part, $wo, $at);
                    $total = $h['transactions']->count();
                    $data = $h['transactions']->slice(($page - 1) * $perPage, $perPage)->map(function ($event) use ($global): array {
                        return $this->receipt($event, $event->movement, $global);
                    })->values()->all();
                }

                return ApiResponse::success($data, meta: ['pagination' => ['current_page' => $page,
                    'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))]])
                    ->header('Cache-Control', 'private, no-store');
            }, attempts: 3);
        } catch (StockConflictException $e) {
            return $this->conflict($e);
        }
    }

    private function input(Request $request, bool $planning, bool $returning = false): array
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Gunakan request body.']]);
        }
        $data = OperationalCalendarInput::validate($request->all(), [
            ...($planning ? ['item_id' => ['required', 'integer', 'min:1']] : []),
            ...($returning ? ['original_issue_id' => ['required', 'integer', 'min:1']] : []),
            'quantity' => ['required', 'string', 'max:19'],
            'expected_sequence_no' => ['required', 'integer', 'between:'.($planning ? '0' : '1').',4294967295'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        foreach (['expected_sequence_no', ...($planning ? ['item_id'] : []), ...($returning ? ['original_issue_id'] : [])] as $field) {
            if (! is_int($data[$field])) {
                throw ValidationException::withMessages([$field => ['Gunakan integer JSON.']]);
            }
        }
        try {
            $qty = StockDecimal::parse($data['quantity']);
            if ($qty <= 0) {
                throw new InvalidArgumentException;
            }
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['quantity' => ['Gunakan string desimal positif dengan maksimal tiga angka pecahan.']]);
        }

        return $data;
    }

    private function part(MaintenanceWorkOrderPart $part, bool $global = true): array
    {
        return ['id' => (int) $part->id, 'work_order_id' => (int) $part->work_order_id,
            'item_id' => (int) $part->item_id, 'qty_requested' => $part->qty_requested,
            'unit' => $part->unit_snapshot, 'created_at' => $part->created_at->toISOString(),
            ...($global ? ['authorized_by' => (int) $part->authorized_by, 'reason' => $part->reason] : [])];
    }

    private function receipt(MaintenancePartIssue $issue, $movement, bool $global = true): array
    {
        return ['id' => (int) $issue->id, 'part_id' => (int) $issue->work_order_part_id,
            'transaction_type' => $issue->transaction_type, 'quantity' => $issue->quantity,
            'original_issue_id' => $issue->original_issue_id === null ? null : (int) $issue->original_issue_id,
            'created_at' => $issue->created_at->toISOString(),
            ...($global ? ['created_by' => (int) $issue->created_by, 'reason' => $issue->reason,
                'stock_movement_id' => (int) $movement->id, 'company_id' => (int) $movement->company_id,
                'quantity_change' => $movement->quantity_change, 'balance_before' => $movement->balance_before,
                'balance_after' => $movement->balance_after] : [])];
    }

    private function conflict(StockConflictException $e): JsonResponse
    {
        return ApiResponse::error($e->getMessage(), 409)->header('Cache-Control', 'private, no-store');
    }
}
