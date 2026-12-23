<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\PublishPreventiveReminderConfig;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\PreventiveReminderHistory;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderConfig;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\PublishPreventiveReminderConfigRequest;
use App\Http\Resources\Api\V1\MaintenancePreventiveReminderData as Data;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenancePreventiveReminderController extends Controller
{
    public function configs(Request $request, Company $company): JsonResponse
    {
        Gate::authorize('viewPreventiveReminderConfig', MaintenanceVehicleProfile::class);
        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
        $filters = $this->filters($request, ['enabled' => ['sometimes', 'boolean']]);
        $query = MaintenanceReminderConfigVersion::query()->where('company_id', $company->id)->with('gaRecipients')
            ->orderByDesc('effective_from')->orderByDesc('id');
        if (isset($filters['enabled'])) {
            $query->where('enabled', (bool) $filters['enabled']);
        }

        return $this->page($query->paginate((int) ($filters['per_page'] ?? 15)), Data::config(...));
    }

    public function effective(Request $request, Company $company, ResolvePreventiveReminderConfig $query): JsonResponse
    {
        Gate::authorize('viewPreventiveReminderConfig', MaintenanceVehicleProfile::class);
        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $company->id);
        $this->noFilters($request);
        $at = CarbonImmutable::now('UTC')->startOfSecond();
        $result = $query->resolve($company->id, $at);

        return $this->success([
            'company_id' => $company->id, 'status' => $result['status'], 'reason_code' => $result['reason_code'],
            'version' => $result['version'] === null ? null : Data::config($result['version']),
        ], meta: ['as_of_utc' => $at->toIso8601String()]);
    }

    public function publish(PublishPreventiveReminderConfigRequest $request, Company $company, PublishPreventiveReminderConfig $action): JsonResponse
    {
        try {
            $result = $action->publish($company->id, $request->validated(), $request->user());

            return $this->success(Data::config($result['row']), $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']]);
        } catch (PreventiveReminderConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
    }

    public function signals(Request $request, PreventiveReminderHistory $history): JsonResponse
    {
        $this->authorizeHistory();
        $filters = $this->filters($request, $this->scopeRules() + ['has_blocked_history' => ['sometimes', 'boolean']]);

        return $this->page($history->signals($filters)->whereIn('owner_company_id', app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['owner_company_id']) ? (int) $filters['owner_company_id'] : null))->paginate((int) ($filters['per_page'] ?? 15)), Data::signal(...), true);
    }

    public function signal(Request $request, MaintenanceReminderSignal $signal, PreventiveReminderHistory $history): JsonResponse
    {
        $this->authorizeHistory();
        $this->noFilters($request);
        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $signal->owner_company_id);

        return $this->success(Data::signal($history->signals()->findOrFail($signal->id)), meta: $this->historyMeta());
    }

    public function deliveries(Request $request, PreventiveReminderHistory $history): JsonResponse
    {
        $this->authorizeHistory();
        $filters = $this->filters($request, $this->scopeRules() + [
            'signal_id' => ['sometimes', 'integer', 'min:1'],
            'recipient_user_id' => ['sometimes', 'integer', 'min:1'],
            'repeat_slot' => ['sometimes', 'integer', 'between:0,4294967295'],
            'status' => ['sometimes', Rule::in(PreventiveReminderHistory::STATUSES)],
        ]);

        return $this->page($history->deliveries($filters)->whereIn('owner_company_id', app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['owner_company_id']) ? (int) $filters['owner_company_id'] : null))->paginate((int) ($filters['per_page'] ?? 15)), Data::delivery(...), true);
    }

    public function delivery(Request $request, MaintenanceReminderDelivery $delivery, PreventiveReminderHistory $history): JsonResponse
    {
        $this->authorizeHistory();
        $this->noFilters($request);
        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $delivery->owner_company_id);

        return $this->success(Data::delivery($history->deliveries()->findOrFail($delivery->id)), meta: $this->historyMeta());
    }

    public function signalEvents(Request $request, MaintenanceReminderSignal $signal): JsonResponse
    {
        $this->authorizeHistory();

        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $signal->owner_company_id);

        return $this->events($request, $signal->events());
    }

    public function deliveryEvents(Request $request, MaintenanceReminderDelivery $delivery): JsonResponse
    {
        $this->authorizeHistory();

        app(ResolveMaintenanceCompanyScope::class)->requireCompany($request->user(), (int) $delivery->owner_company_id);

        return $this->events($request, $delivery->events());
    }

    private function events(Request $request, $query): JsonResponse
    {
        $filters = $this->filters($request, ['event' => ['sometimes', Rule::in(MaintenanceReminderEvent::EVENTS)]]);
        if (isset($filters['event'])) {
            $query->where('event', $filters['event']);
        }

        return $this->page($query->paginate((int) ($filters['per_page'] ?? 15)), Data::event(...), true);
    }

    private function authorizeHistory(): void
    {
        Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class);
    }

    private function scopeRules(): array
    {
        return [
            'owner_company_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'kind' => ['sometimes', Rule::in(PreventiveReminderHistory::KINDS)],
            'stage' => ['sometimes', Rule::in(PreventiveReminderHistory::STAGES)],
        ];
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
            throw ValidationException::withMessages(['query' => ['Endpoint ini tidak menerima filter.']]);
        }
    }

    private function page(LengthAwarePaginator $page, callable $map, bool $history = false): JsonResponse
    {
        return $this->success($page->getCollection()->map(fn ($row) => $map($row))->values()->all(), meta: [
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ] + ($history ? $this->historyMeta() : []));
    }

    private function historyMeta(): array
    {
        return ['evaluation_basis' => 'recorded_history_not_current_eligibility'];
    }

    private function success(mixed $data, int $status = 200, array $meta = []): JsonResponse
    {
        return ApiResponse::success($data, status: $status, meta: $meta + [
            'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta',
        ])->header('Cache-Control', 'private, no-store');
    }
}
