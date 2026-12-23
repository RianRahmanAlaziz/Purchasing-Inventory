<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Actions\ProposeMaintenanceAtkProcurement;
use App\Domain\Maintenance\Actions\RecordMaintenanceAtkCount;
use App\Domain\Maintenance\Models\MaintenanceAtkProcurementProposal;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MaintenanceAtkProcurementController extends Controller
{
    public function lowStock(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $this->authorizeRead($request);
            $filters = $this->filters($request, false);
            $company = Company::query()->findOrFail((int) $filters['company_id']);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
            $stock = Item::stockExpression((int) $company->id);
            $query = Item::query()->atk()->inInventory()
                ->where('items.is_active', true)
                ->whereHas('category', static fn (Builder $q) => $q->where('is_active', true))
                ->whereHas('balances', static fn (Builder $q) => $q->where('company_id', $company->id))
                ->whereRaw($stock.' <= items.minimum_stock')
                ->select('items.id', 'items.sku', 'items.name', 'items.unit', 'items.minimum_stock', 'items.maximum_stock')
                ->selectRaw($stock.' AS company_stock_quantity')
                ->withCasts(['company_stock_quantity' => 'decimal:3']);
            if (isset($filters['item_id'])) {
                $query->whereKey((int) $filters['item_id']);
            }
            $rows = $query->orderBy('items.id')->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
            $data = $rows->getCollection()->map(static fn (Item $item): array => [
                'item_id' => (int) $item->id, 'sku' => $item->sku, 'name' => $item->name, 'unit' => $item->unit,
                'stock_quantity' => $item->company_stock_quantity, 'minimum_stock' => $item->minimum_stock,
                'maximum_stock' => $item->maximum_stock,
            ])->values()->all();

            return ApiResponse::success($data, meta: ['company_id' => (int) $company->id,
                'balance_basis' => 'recorded_company_locations', 'as_of' => CarbonImmutable::now('UTC')->toISOString(),
                'pagination' => $this->pagination($rows)])->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    public function store(Request $request, ProposeMaintenanceAtkProcurement $action): JsonResponse
    {
        RecordMaintenanceAtkCount::authorize($request->user(), ProposeMaintenanceAtkProcurement::WRITE);
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Gunakan request body.']]);
        }
        $decimal = 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D';
        $data = OperationalCalendarInput::validate($request->all(), [
            'item_id' => ['required', 'integer', 'min:1'],
            'company_id' => ['required', 'integer', 'min:1'],
            'expected_stock' => ['required', 'string', $decimal],
            'quantity' => ['required', 'string', $decimal, 'not_in:0,0.0,0.00,0.000'],
            'proposal_type' => ['required', 'string', 'in:monthly,urgent'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        foreach (['item_id', 'company_id'] as $field) {
            if (! is_int($data[$field])) {
                throw ValidationException::withMessages([$field => ['Gunakan integer JSON.']]);
            }
        }
        try {
            $result = $action->execute($data['item_id'], $data['company_id'], $data['expected_stock'],
                $data['quantity'], $data['proposal_type'], $data['reason'], $data['idempotency_key'], $request->user());

            return ApiResponse::success($action->receipt($result['row']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (StockConflictException $e) {
            return ApiResponse::error($e->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
    }

    public function index(Request $request, ProposeMaintenanceAtkProcurement $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $action): JsonResponse {
            $this->authorizeRead($request);
            $filters = $this->filters($request, true);
            $company = Company::query()->findOrFail((int) $filters['company_id']);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
            $from = CarbonImmutable::parse($filters['month'].'-01', 'Asia/Jakarta')->startOfDay();
            if ($from->year < 1970 || $from->year > 9998) {
                throw ValidationException::withMessages(['month' => ['Bulan di luar rentang yang didukung.']]);
            }
            $query = MaintenanceAtkProcurementProposal::query()->where('company_id', $company->id)
                ->where('created_at', '>=', $from->utc()->toDateTimeString())
                ->where('created_at', '<', $from->addMonth()->utc()->toDateTimeString());
            foreach (['item_id', 'proposal_type'] as $field) {
                if (isset($filters[$field])) {
                    $query->where($field, $filters[$field]);
                }
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('id')
                ->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));

            return ApiResponse::success($rows->getCollection()->map(fn ($row) => $action->receipt($row))->values()->all(),
                meta: ['company_id' => (int) $company->id, 'month' => $filters['month'], 'timezone' => 'Asia/Jakarta',
                    'pagination' => $this->pagination($rows)])->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    private function authorizeRead(Request $request): void
    {
        $actor = User::query()->sharedLock()->find($request->user()->id);
        abort_if($actor === null, 403);
        RecordMaintenanceAtkCount::authorize($actor, ProposeMaintenanceAtkProcurement::READ);
    }

    private function filters(Request $request, bool $history): array
    {
        if ($request->all() !== $request->query()) {
            throw ValidationException::withMessages(['input' => ['Gunakan query parameter.']]);
        }

        return OperationalCalendarInput::validate($request->query(), [
            'company_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...($history ? ['month' => ['required', 'string', 'date_format:Y-m'],
                'proposal_type' => ['sometimes', 'string', 'in:monthly,urgent']] : []),
        ]);
    }

    private function pagination($rows): array
    {
        return ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(), 'total' => $rows->total()];
    }
}
