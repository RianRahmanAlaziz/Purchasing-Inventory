<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MaintenanceAtkReportController extends Controller
{
    public const MAX_DAYS = 366;

    public function summary(Request $request): JsonResponse
    {
        return $this->report($request, true);
    }

    public function movements(Request $request): JsonResponse
    {
        return $this->report($request, false);
    }

    private function report(Request $request, bool $summary): JsonResponse
    {
        return DB::transaction(function () use ($request, $summary): JsonResponse {
            $actor = User::query()->sharedLock()->find($request->user()->id);
            abort_unless($actor !== null && $actor->is_active
                && ($actor->roles()->where('guard_name', 'web')->exists() || $actor->employee()->where('is_active', true)->exists())
                && $actor->can('inventory.view')
                && $actor->can('maintenance.atk.view')
                && $actor->can('maintenance.atk.view-all-companies'), 403);

            if ($request->all() !== $request->query()) {
                throw ValidationException::withMessages(['input' => ['Gunakan query parameter.']]);
            }
            $filters = OperationalCalendarInput::validate($request->query(), [
                'company_id' => ['required', 'integer', 'min:1'],
                'date_from' => ['required', 'string', 'date_format:Y-m-d'],
                'date_to' => ['required', 'string', 'date_format:Y-m-d'],
                'item_id' => ['sometimes', 'integer', 'min:1'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ...($summary ? [] : ['direction' => ['sometimes', 'string', 'in:in,out,neutral']]),
            ]);
            $from = CarbonImmutable::parse($filters['date_from'], 'Asia/Jakarta')->startOfDay();
            $to = CarbonImmutable::parse($filters['date_to'], 'Asia/Jakarta')->startOfDay();
            if ($from->year < 1970 || $to->year > 9998 || $to->lessThan($from)
                || $to->greaterThan($from->addDays(self::MAX_DAYS - 1))) {
                throw ValidationException::withMessages(['date_to' => ['Rentang tanggal harus berurutan dan maksimal 366 hari.']]);
            }
            // Resolve the historical identity; inactive PT authorization still fails closed.
            $company = Company::withTrashed()->findOrFail((int) $filters['company_id']);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
            $query = StockMovement::query()
                ->where('company_id', $company->id)
                ->where('created_at', '>=', $from->utc()->toDateTimeString())
                ->where('created_at', '<', $to->addDay()->utc()->toDateTimeString())
                ->whereIn('item_id', Item::query()->atk()->select('items.id'));
            if (isset($filters['item_id'])) {
                $query->where('item_id', (int) $filters['item_id']);
            }
            $page = (int) ($filters['page'] ?? 1);
            $perPage = (int) ($filters['per_page'] ?? 15);
            if ($summary) {
                // Exact SQL DECIMAL arithmetic, no summing unlike SKU/units.
                // Aggregate before pagination; only SKUs with movements appear.
                $rows = $query->select('item_id')
                    ->selectRaw('SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END) AS qty_in')
                    ->selectRaw('SUM(CASE WHEN quantity_change < 0 THEN -quantity_change ELSE 0 END) AS qty_out')
                    ->selectRaw('SUM(quantity_change) AS qty_net')
                    ->selectRaw('COUNT(*) AS movement_count')
                    ->selectRaw('SUM(CASE WHEN quantity_change = 0 THEN 1 ELSE 0 END) AS neutral_count')
                    ->withCasts(['qty_in' => 'decimal:3', 'qty_out' => 'decimal:3', 'qty_net' => 'decimal:3'])
                    ->with('item:id,sku,name,unit,is_active,category_id')
                    ->groupBy('item_id')->orderBy('item_id')
                    ->paginate($perPage, ['*'], 'page', $page);
                $data = $rows->getCollection()->map(static fn (StockMovement $row): array => [
                    'item_id' => (int) $row->item_id,
                    'sku' => $row->item->sku, 'name' => $row->item->name, 'unit' => $row->item->unit,
                    'category_id' => (int) $row->item->category_id, 'is_active' => (bool) $row->item->is_active,
                    'qty_in' => $row->qty_in, 'qty_out' => $row->qty_out, 'qty_net' => $row->qty_net,
                    'movement_count' => (int) $row->movement_count, 'neutral_count' => (int) $row->neutral_count,
                ])->values()->all();
            } else {
                match ($filters['direction'] ?? null) {
                    'in' => $query->where('quantity_change', '>', 0),
                    'out' => $query->where('quantity_change', '<', 0),
                    'neutral' => $query->where('quantity_change', '=', 0),
                    default => null,
                };
                $rows = $query->with('item:id,sku,name,unit')->orderByDesc('created_at')->orderByDesc('id')
                    ->paginate($perPage, ['*'], 'page', $page);
                $data = $rows->getCollection()->map(static fn (StockMovement $row): array => [
                    'id' => (int) $row->id, 'item_id' => (int) $row->item_id,
                    'sku' => $row->item->sku, 'name' => $row->item->name, 'unit' => $row->item->unit,
                    'company_id' => (int) $row->company_id, 'movement_type' => $row->movement_type,
                    'quantity_change' => $row->quantity_change, 'balance_before' => $row->balance_before,
                    'balance_after' => $row->balance_after, 'created_by' => (int) $row->created_by,
                    'reason' => $row->reason, 'created_at' => $row->created_at->toISOString(),
                ])->values()->all();
            }

            return ApiResponse::success($data, meta: [
                'company_id' => (int) $company->id, 'company_name' => $company->name,
                'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'],
                'timezone' => 'Asia/Jakarta', 'classification_basis' => 'current_item_category',
                'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(), 'total' => $rows->total()],
            ])->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }
}
