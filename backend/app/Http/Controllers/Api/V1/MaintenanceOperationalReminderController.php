<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\RecordOperationalReminder;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceOperationalReminder;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\RecordOperationalReminderRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class MaintenanceOperationalReminderController extends Controller
{
    public function index(Request $request, MaintenanceVehicleProfile $profile): JsonResponse
    {
        Gate::authorize('viewReminders', $profile);
        $filters = $request->validate([
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $profile->operationalReminders();
        if (isset($filters['date'])) {
            $query->where('obligation_date', $filters['date']);
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(fn ($row) => $this->data($row))->values()->all(),
            meta: ['timezone' => 'Asia/Jakarta', 'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ]]);
    }

    public function store(RecordOperationalReminderRequest $request, MaintenanceVehicleProfile $profile, RecordOperationalReminder $action): JsonResponse
    {
        try {
            $result = $action->record($profile, $request->validated(), $request->user());

            return ApiResponse::success($this->data($result['row']), 'Histori reminder manual tersedia.',
                $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']]);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    private function data(MaintenanceOperationalReminder $row): array
    {
        return [
            'id' => $row->id, 'vehicle_profile_id' => $row->vehicle_profile_id,
            'obligation_date' => $row->obligation_date->toDateString(),
            'calendar_version_id' => $row->calendar_version_id, 'pic_assignment_id' => $row->pic_assignment_id,
            'recipient_user_id' => $row->recipient_user_id, 'actor_id' => $row->actor_id,
            'channel' => $row->channel, 'note' => $row->note,
            'reminded_at' => $row->reminded_at->toIso8601String(), 'created_at' => $row->created_at->toIso8601String(),
        ];
    }
}
