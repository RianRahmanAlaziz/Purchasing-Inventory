<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ManageDocumentRules;
use App\Domain\Maintenance\Actions\ManageDocumentEvidence;
use App\Domain\Maintenance\Actions\ManageDocumentChecks;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\DocumentWorkflowRequest;
use App\Http\Resources\Api\V1\MaintenanceDocumentWorkflowData as Data;
use App\Support\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceDocumentWorkflowController extends Controller
{
    public function requirements(Request $request, MaintenanceVehicleProfile $profile): JsonResponse
    {
        Gate::authorize('viewDocuments', $profile);
        $filters = $this->filters($request, ['document_type' => ['sometimes', Rule::in(MaintenanceDocumentRequirement::TYPES)]]);
        $query = $profile->documentRequirements();
        if (isset($filters['document_type'])) {
            $query->where('document_type', $filters['document_type']);
        }

        return $this->page($query->reorder('id')->paginate((int) ($filters['per_page'] ?? 15)), Data::requirement(...));
    }

    public function requirement(Request $request, MaintenanceDocumentRequirement $requirement): JsonResponse
    {
        Gate::authorize('viewDocuments', $requirement->vehicleProfile);
        $this->noFilters($request);

        return $this->success(Data::requirement($requirement));
    }

    public function rules(Request $request, MaintenanceDocumentRequirement $requirement): JsonResponse
    {
        Gate::authorize('viewDocuments', $requirement->vehicleProfile);
        $filters = $this->historyFilters($request);
        $query = $requirement->ruleVersions()->with('decision');
        $this->statusFilter($query, $filters);

        return $this->page($query->paginate((int) ($filters['per_page'] ?? 15)), Data::rule(...));
    }

    public function rule(Request $request, MaintenanceDocumentRuleVersion $rule): JsonResponse
    {
        Gate::authorize('viewDocuments', $rule->requirement->vehicleProfile);
        $this->noFilters($request);

        return $this->success(Data::rule($rule->load('decision'), true));
    }

    public function versions(Request $request, MaintenanceDocumentRequirement $requirement): JsonResponse
    {
        Gate::authorize('viewDocuments', $requirement->vehicleProfile);
        $filters = $this->historyFilters($request, ['change_kind' => ['sometimes', Rule::in(['initial', 'renewal', 'correction'])]]);
        $query = $requirement->documentVersions()->with(['decision', 'file']);
        $this->statusFilter($query, $filters);
        if (isset($filters['change_kind'])) {
            $query->where('change_kind', $filters['change_kind']);
        }

        return $this->page($query->paginate((int) ($filters['per_page'] ?? 15)), Data::version(...));
    }

    public function version(Request $request, MaintenanceDocumentVersion $version): JsonResponse
    {
        Gate::authorize('viewDocuments', $version->requirement->vehicleProfile);
        $this->noFilters($request);

        return $this->success(Data::version($version->load(['decision', 'file']), true));
    }

    public function checks(Request $request, MaintenanceDocumentRequirement $requirement): JsonResponse
    {
        Gate::authorize('viewDocuments', $requirement->vehicleProfile);
        $filters = $this->historyFilters($request, ['result' => ['sometimes', Rule::in(MaintenanceDocumentCheck::RESULTS)]]);
        $query = $requirement->checks()->with('decision');
        $this->statusFilter($query, $filters);
        if (isset($filters['result'])) {
            $query->where('result', $filters['result']);
        }

        return $this->page($query->paginate((int) ($filters['per_page'] ?? 15)), Data::check(...));
    }

    public function check(Request $request, MaintenanceDocumentCheck $check): JsonResponse
    {
        Gate::authorize('viewDocuments', $check->requirement->vehicleProfile);
        $this->noFilters($request);

        return $this->success(Data::check($check->load('decision'), true));
    }

    public function proposeRule(DocumentWorkflowRequest $request, MaintenanceVehicleProfile $profile, string $type, ManageDocumentRules $action): JsonResponse
    {
        return $this->command(fn () => $action->propose((int) $profile->id, $type, $request->validated(), $request->user()),
            fn ($row) => Data::rule($row->load('decision'), true));
    }

    public function submitVersion(DocumentWorkflowRequest $request, MaintenanceDocumentRequirement $requirement, ManageDocumentEvidence $action): JsonResponse
    {
        return $this->command(fn () => $action->submit((int) $requirement->id, $request->validated(), $request->user()),
            fn ($row) => Data::version($row->load(['decision', 'file']), true));
    }

    public function submitCheck(DocumentWorkflowRequest $request, MaintenanceDocumentRequirement $requirement, ManageDocumentChecks $action): JsonResponse
    {
        return $this->command(fn () => $action->submit((int) $requirement->id, $request->validated(), $request->user()),
            fn ($row) => Data::check($row->load('decision'), true));
    }

    public function approveRule(DocumentWorkflowRequest $request, MaintenanceDocumentRuleVersion $rule, ManageDocumentRules $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $rule->id, true, $request->validated(), $request->user()), Data::decision(...));
    }

    public function rejectRule(DocumentWorkflowRequest $request, MaintenanceDocumentRuleVersion $rule, ManageDocumentRules $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $rule->id, false, $request->validated(), $request->user()), Data::decision(...));
    }

    public function approveVersion(DocumentWorkflowRequest $request, MaintenanceDocumentVersion $version, ManageDocumentEvidence $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $version->id, true, $request->validated(), $request->user()), Data::decision(...));
    }

    public function rejectVersion(DocumentWorkflowRequest $request, MaintenanceDocumentVersion $version, ManageDocumentEvidence $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $version->id, false, $request->validated(), $request->user()), Data::decision(...));
    }

    public function approveCheck(DocumentWorkflowRequest $request, MaintenanceDocumentCheck $check, ManageDocumentChecks $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $check->id, true, $request->validated(), $request->user()), Data::decision(...));
    }

    public function rejectCheck(DocumentWorkflowRequest $request, MaintenanceDocumentCheck $check, ManageDocumentChecks $action): JsonResponse
    {
        return $this->command(fn () => $action->decide((int) $check->id, false, $request->validated(), $request->user()), Data::decision(...));
    }

    private function command(callable $execute, callable $map): JsonResponse
    {
        try {
            $result = $execute();

            return $this->success($map($result['row']), $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']]);
        } catch (DocumentWorkflowConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        } catch (MaintenanceDocumentFileException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->httpStatus)->header('Cache-Control', 'private, no-store');
        }
    }

    private function historyFilters(Request $request, array $extra = []): array
    {
        return $this->filters($request, ['status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected'])], ...$extra]);
    }

    private function filters(Request $request, array $extra = []): array
    {
        $rules = ['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra];
        foreach (array_keys($request->query()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Filter tidak didukung.']]);
            }
        }

        return Validator::make($request->query(), $rules)->validate();
    }

    private function noFilters(Request $request): void
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Endpoint detail tidak menerima filter.']]);
        }
    }

    private function statusFilter($query, array $filters): void
    {
        if (($filters['status'] ?? null) === 'pending') {
            $query->whereDoesntHave('decision');
        } elseif (isset($filters['status'])) {
            $query->whereHas('decision', fn ($decision) => $decision->where('decision', $filters['status']));
        }
    }

    private function page(LengthAwarePaginator $page, callable $map): JsonResponse
    {
        // Use a closure: Collection::map supplies an index as second arg.
        return $this->success($page->getCollection()->map(fn ($row) => $map($row))->values()->all(), 200, [
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function success(mixed $data, int $status = 200, array $meta = []): JsonResponse
    {
        return ApiResponse::success($data, status: $status, meta: $meta + [
            'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta',
        ])->header('Cache-Control', 'private, no-store');
    }
}
