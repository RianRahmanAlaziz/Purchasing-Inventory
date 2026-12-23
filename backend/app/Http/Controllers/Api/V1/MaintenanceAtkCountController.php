<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Maintenance\Actions\RecordMaintenanceAtkCount;
use App\Domain\Maintenance\Models\MaintenanceAtkCount;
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

final class MaintenanceAtkCountController extends Controller
{
    public function store(Request $request, RecordMaintenanceAtkCount $action): JsonResponse
    {
        RecordMaintenanceAtkCount::authorize($request->user(), RecordMaintenanceAtkCount::WRITE);
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Gunakan request body.']]);
        }
        $quantity = 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D';
        $data = OperationalCalendarInput::validate($request->all(), [
            'item_id' => ['required', 'integer', 'min:1'],
            'company_id' => ['required', 'integer', 'min:1'],
            'expected_quantity' => ['required', 'string', $quantity],
            'counted_quantity' => ['required', 'string', $quantity],
            'count_type' => ['required', 'string', 'in:monthly,ad_hoc'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        foreach (['item_id', 'company_id'] as $field) {
            if (! is_int($data[$field])) {
                throw ValidationException::withMessages([$field => ['Gunakan integer JSON.']]);
            }
        }
        try {
            $result = $action->execute($data['item_id'], $data['company_id'], $data['expected_quantity'],
                $data['counted_quantity'], $data['count_type'], $data['reason'], $data['idempotency_key'], $request->user());

            return ApiResponse::success($action->receipt($result['row']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (StockConflictException $e) {
            return ApiResponse::error($e->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
    }

    public function index(Request $request, RecordMaintenanceAtkCount $action): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $action): JsonResponse {
                $actor = User::query()->sharedLock()->find($request->user()->id);
                abort_if($actor === null, 403);
                RecordMaintenanceAtkCount::authorize($actor, RecordMaintenanceAtkCount::READ);
                if ($request->all() !== $request->query()) {
                    throw ValidationException::withMessages(['input' => ['Gunakan query parameter.']]);
                }
                $filters = OperationalCalendarInput::validate($request->query(), [
                    'company_id' => ['required', 'integer', 'min:1'],
                    'month' => ['required', 'string', 'date_format:Y-m'],
                    'item_id' => ['sometimes', 'integer', 'min:1'],
                    'count_type' => ['sometimes', 'string', 'in:monthly,ad_hoc'],
                    'page' => ['sometimes', 'integer', 'between:1,100000'],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ]);
                $from = CarbonImmutable::parse($filters['month'].'-01', 'Asia/Jakarta')->startOfDay();
                if ($from->year < 1970 || $from->year > 9998) {
                    throw ValidationException::withMessages(['month' => ['Bulan di luar rentang yang didukung.']]);
                }
                $company = Company::query()->findOrFail((int) $filters['company_id']);
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
                $query = MaintenanceAtkCount::query()->where('company_id', $company->id)
                    ->where('created_at', '>=', $from->utc()->toDateTimeString())
                    ->where('created_at', '<', $from->addMonth()->utc()->toDateTimeString());
                foreach (['item_id', 'count_type'] as $field) {
                    if (isset($filters[$field])) {
                        $query->where($field, $filters[$field]);
                    }
                }
                // Historical counts remain visible after reclassification.
                $rows = $query->orderByDesc('created_at')->orderByDesc('id')
                    ->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
                $data = $rows->getCollection()->map(function (MaintenanceAtkCount $row) use ($action): array {
                    $action->verify($row);

                    return $action->receipt($row);
                })->values()->all();

                return ApiResponse::success($data, meta: [
                    'company_id' => (int) $company->id, 'month' => $filters['month'], 'timezone' => 'Asia/Jakarta',
                    'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                        'per_page' => $rows->perPage(), 'total' => $rows->total()],
                ])->header('Cache-Control', 'private, no-store');
            }, attempts: 3);
        } catch (StockConflictException $e) {
            return ApiResponse::error($e->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
    }
}
