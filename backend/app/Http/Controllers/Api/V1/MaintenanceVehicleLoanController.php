<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\CreateMaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Policies\MaintenanceVehicleLoanPolicy;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceVehicleLoanState;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MaintenanceVehicleLoanController extends Controller
{
    public function store(Request $request, CreateMaintenanceVehicleLoan $action): JsonResponse
    {
        abort_unless($request->user()->can('maintenance.vehicle-loans.create'), 403);
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => 'Gunakan request body.']);
        }
        $data = OperationalCalendarInput::validate($request->all(), [
            'asset_id' => ['required', 'integer', 'min:1'],
            'planned_start_at' => ['required', 'string', 'max:25'],
            'planned_end_at' => ['required', 'string', 'max:25'],
            'purpose' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        if (! is_int($data['asset_id'])) {
            throw ValidationException::withMessages(['asset_id' => 'Gunakan integer JSON.']);
        }
        $result = $action->execute($data['asset_id'], $data['planned_start_at'], $data['planned_end_at'],
            $data['purpose'], $data['idempotency_key'], $request->user());
        return ApiResponse::success($this->receipt($result['loan']), status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }

    public function vehicles(Request $request): JsonResponse
    {
        return $this->read($request, function (User $user) use ($request): JsonResponse {
            $filters = $this->filters($request, true);
            $company = (int) $filters['company_id'];
            abort_unless(app(MaintenanceVehicleLoanPolicy::class)->create($user, $company), 403);
            $rows = MaintenanceAsset::query()->where('company_id', $company)->where('is_active', true)
                ->where('asset_type', 'vehicle')->whereHas('vehicleProfile', fn ($q) => $q->whereIn('meter_mode', ['odometer_km', 'both']))
                ->orderBy('id')->paginate((int) ($filters['per_page'] ?? 15), ['id', 'asset_code', 'asset_name', 'company_id'], 'page', (int) ($filters['page'] ?? 1));
            return $this->page($rows, $rows->items());
        });
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listing($request, true);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, false);
    }

    private function listing(Request $request, bool $own): JsonResponse
    {
        return $this->read($request, function (User $user) use ($request, $own): JsonResponse {
            $filters = $this->filters($request, ! $own);
            $query = MaintenanceVehicleLoan::query();
            if ($own) {
                abort_unless($user->can('maintenance.vehicle-loans.view-own') && $user->employee()->where('is_active', true)->exists(), 403);
                $query->where('borrower_id', $user->id);
            } else {
                $company = (int) $filters['company_id'];
                abort_unless($user->roles()->where('guard_name', 'web')->exists()
                    && $user->can('maintenance.vehicle-loans.view')
                    && app(ResolveMaintenanceCompanyScope::class)->allows($user, $company), 403);
                $query->where('company_id', $company);
            }
            $rows = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
            return $this->page($rows, $rows->getCollection()->map(fn ($loan) => $this->receipt($loan))->all());
        });
    }

    public function show(Request $request, string $loan): JsonResponse
    {
        return $this->read($request, function (User $user) use ($request, $loan): JsonResponse {
            OperationalCalendarInput::validate($request->all(), []);
            $row = MaintenanceVehicleLoan::query()->findOrFail($loan);
            abort_unless(app(MaintenanceVehicleLoanPolicy::class)->view($user, $row), 403);
            return ApiResponse::success($this->receipt($row))->header('Cache-Control', 'private, no-store');
        });
    }

    private function read(Request $request, callable $callback): JsonResponse
    {
        return DB::transaction(function () use ($request, $callback): JsonResponse {
            $user = User::query()->sharedLock()->find($request->user()->id);
            abort_unless($user && $user->is_active, 403);
            return $callback($user);
        }, 3);
    }

    private function filters(Request $request, bool $company): array
    {
        if ($request->all() !== $request->query()) {
            throw ValidationException::withMessages(['input' => 'Gunakan query parameter.']);
        }
        return OperationalCalendarInput::validate($request->query(), [
            ...($company ? ['company_id' => ['required', 'integer', 'min:1']] : []),
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
    }

    private function page($rows, array $data): JsonResponse
    {
        return ApiResponse::success($data, meta: ['pagination' => [
            'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(), 'total' => $rows->total(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function receipt(MaintenanceVehicleLoan $loan): array
    {
        $state = app(ResolveMaintenanceVehicleLoanState::class)->resolve($loan, CarbonImmutable::now('UTC'));
        abort_if($state['status'] === 'unknown', 409, 'Histori peminjaman tidak konsisten.');
        return ['id' => (int) $loan->id, 'loan_no' => $loan->loan_no, 'asset_id' => (int) $loan->asset_id,
            'company_id' => (int) $loan->company_id, 'borrower_id' => (int) $loan->borrower_id,
            'purpose' => $loan->purpose, 'planned_start_at' => $loan->planned_start_at->toISOString(),
            'planned_end_at' => $loan->planned_end_at->toISOString(), 'created_at' => $loan->created_at->toISOString(), ...$state];
    }
}
