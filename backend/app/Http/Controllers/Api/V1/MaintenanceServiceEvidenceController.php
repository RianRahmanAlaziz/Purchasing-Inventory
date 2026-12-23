<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\DecideServiceEvidence;
use App\Domain\Maintenance\Actions\SubmitServiceEvidence;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\DecideServiceEvidenceRequest;
use App\Http\Requests\V1\Maintenance\SubmitServiceEvidenceRequest;
use App\Http\Resources\Api\V1\MaintenanceServiceEvidenceData;
use App\Support\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceServiceEvidenceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->submissions($request, null);
    }

    public function forPlan(Request $request, MaintenancePlan $plan): JsonResponse
    {
        return $this->submissions($request, $plan);
    }

    private function submissions(Request $request, ?MaintenancePlan $plan): JsonResponse
    {
        $this->authorizeHistory();
        $filters = $this->filters($request, [
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected'])],
            ...($plan === null ? [
                'plan_id' => ['sometimes', 'integer', 'min:1'],
                'company_id' => ['sometimes', 'integer', 'min:1'],
                'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            ] : []),
        ]);
        $query = MaintenanceServiceSubmission::query()->with('decision');
        $allowed = app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        $query->whereHas('plan.vehicleProfile.asset', fn ($asset) => $asset->whereIn('company_id', $allowed));
        if ($plan !== null || isset($filters['plan_id'])) {
            $query->where('plan_id', $plan?->id ?? $filters['plan_id']);
        }
        if (isset($filters['company_id'])) {
            $query->whereHas('plan.vehicleProfile.asset', fn ($asset) => $asset->where('company_id', $filters['company_id']));
        }
        if (isset($filters['vehicle_profile_id'])) {
            $query->whereHas('plan', fn ($p) => $p->where('vehicle_profile_id', $filters['vehicle_profile_id']));
        }
        if (($filters['status'] ?? null) === 'pending') {
            $query->whereDoesntHave('decision');
        } elseif (isset($filters['status'])) {
            $query->whereHas('decision', fn ($decision) => $decision->where('decision', $filters['status']));
        }
        $page = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return $this->page($page, MaintenanceServiceEvidenceData::submission(...));
    }

    public function show(MaintenanceServiceSubmission $submission): JsonResponse
    {
        $this->authorizeHistory();

        app(ResolveMaintenanceCompanyScope::class)->requireCompany(request()->user(), (int) $submission->plan->vehicleProfile->asset->company_id);

        return ApiResponse::success(MaintenanceServiceEvidenceData::submission($submission->load('decision')));
    }

    public function store(SubmitServiceEvidenceRequest $request, MaintenancePlan $plan, SubmitServiceEvidence $action): JsonResponse
    {
        try {
            $result = $action->submit((int) $plan->id, $request->validated(), $request->user());

            return ApiResponse::success(
                MaintenanceServiceEvidenceData::submission($result['row']->load('decision')),
                'Pengajuan bukti servis tersedia.',
                $result['replayed'] ? 200 : 201,
                ['replayed' => $result['replayed']],
            );
        } catch (ServiceEvidenceConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function approve(DecideServiceEvidenceRequest $request, MaintenanceServiceSubmission $submission, DecideServiceEvidence $action): JsonResponse
    {
        return $this->decide($request, $submission, $action, true);
    }

    public function reject(DecideServiceEvidenceRequest $request, MaintenanceServiceSubmission $submission, DecideServiceEvidence $action): JsonResponse
    {
        return $this->decide($request, $submission, $action, false);
    }

    private function decide(DecideServiceEvidenceRequest $request, MaintenanceServiceSubmission $submission, DecideServiceEvidence $action, bool $approve): JsonResponse
    {
        try {
            $result = $action->decide((int) $submission->id, $approve, $request->validated(), $request->user());

            return ApiResponse::success(
                MaintenanceServiceEvidenceData::decision($result['row']),
                'Keputusan bukti servis tersedia.',
                $result['replayed'] ? 200 : 201,
                ['replayed' => $result['replayed']],
            );
        } catch (ServiceEvidenceConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function records(Request $request, MaintenancePlan $plan): JsonResponse
    {
        $this->authorizeHistory();
        $filters = $this->filters($request);
        $page = $plan->serviceRecords()->with('decision')->paginate((int) ($filters['per_page'] ?? 15));

        return $this->page($page, MaintenanceServiceEvidenceData::record(...));
    }

    public function cycles(Request $request, MaintenancePlan $plan): JsonResponse
    {
        $this->authorizeHistory();
        $filters = $this->filters($request, [
            'status' => ['sometimes', Rule::in(['open', 'closed'])],
        ]);
        $query = $plan->serviceCycles();
        if (($filters['status'] ?? null) === 'open') {
            $query->where('open_slot', 1);
        } elseif (($filters['status'] ?? null) === 'closed') {
            $query->whereNull('open_slot');
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 15));

        return $this->page($page, MaintenanceServiceEvidenceData::cycle(...));
    }

    private function authorizeHistory(): void
    {
        Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class);
    }

    private function filters(Request $request, array $extra = []): array
    {
        $rules = [
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...$extra,
        ];
        foreach (array_keys($request->query()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Filter tidak didukung.']]);
            }
        }

        return $request->validate($rules);
    }

    private function page(LengthAwarePaginator $page, callable $map): JsonResponse
    {
        return ApiResponse::success($page->getCollection()->map($map)->values()->all(), meta: [
            'scope' => 'global_read_provisional',
            'timezone' => 'Asia/Jakarta',
            'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ]);
    }
}
