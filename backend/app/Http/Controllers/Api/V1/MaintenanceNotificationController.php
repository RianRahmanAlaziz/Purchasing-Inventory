<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Notifications\PreventiveReminderNotification;
use App\Domain\Maintenance\Queries\PreventiveReminderInbox;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MaintenanceNotificationController extends Controller
{
    public function index(Request $request, PreventiveReminderInbox $inbox): JsonResponse
    {
        return DB::transaction(function () use ($request, $inbox): JsonResponse {
            $user = $this->authorizeRecipient($request);
            $rules = ['page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'unread_only' => ['sometimes', 'boolean']];
            foreach (array_keys($request->query()) as $field) {
                if (! array_key_exists($field, $rules)) {
                    throw ValidationException::withMessages([$field => ['Filter tidak didukung.']]);
                }
            }
            $filters = Validator::make($request->query(), $rules)->validate();
            $query = $inbox->rows($user);
            if ((bool) ($filters['unread_only'] ?? false)) {
                $query->whereNull('notifications.read_at');
            }
            $page = $query->paginate((int) ($filters['per_page'] ?? 15));
            $unread = $inbox->owned($user)->whereNull('notifications.read_at')->count();

            return $this->success([
                'unread_count' => $unread,
                'notifications' => $page->getCollection()->map(fn ($row) => $this->serialize($row))->values()->all(),
            ], ['pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()]]);
        }, attempts: 3);
    }

    public function markRead(Request $request, string $notification, PreventiveReminderInbox $inbox): JsonResponse
    {
        return DB::transaction(function () use ($request, $notification, $inbox): JsonResponse {
            $user = $this->authorizeRecipient($request);
            $this->noInput($request);
            $query = $inbox->owned($user)->where('notifications.id', $notification);
            $row = (clone $query)->lockForUpdate()->first(['notifications.id', 'notifications.read_at']);
            abort_if($row === null, 404);
            if ($row->read_at === null) {
                $at = CarbonImmutable::now('UTC')->startOfSecond();
                $query->whereNull('notifications.read_at')->update(['read_at' => $at, 'updated_at' => $at]);
                $row->read_at = $at->toDateTimeString();
            }

            return $this->success(['id' => $row->id, 'read_at' => $this->timestamp($row->read_at)]);
        }, attempts: 3);
    }

    public function markAllRead(Request $request, PreventiveReminderInbox $inbox): JsonResponse
    {
        return DB::transaction(function () use ($request, $inbox): JsonResponse {
            $user = $this->authorizeRecipient($request);
            $this->noInput($request);
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $count = $inbox->owned($user)->whereNull('notifications.read_at')
                ->update(['read_at' => $at, 'updated_at' => $at]);

            return $this->success(['updated_count' => $count]);
        }, attempts: 3);
    }

    private function authorizeRecipient(Request $request): User
    {
        $user = User::query()->sharedLock()->findOrFail($request->user()->id);
        Gate::forUser($user)->authorize('receivePreventiveReminders', MaintenanceVehicleProfile::class);

        return $user;
    }

    private function noInput(Request $request): void
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['input' => ['Endpoint ini tidak menerima parameter tambahan.']]);
        }
    }

    private function serialize(object $row): array
    {
        // Historical metadata is optional; never spread raw JSON or trust
        // stored title, message, identifiers or recipient fields.
        $data = json_decode($row->data, true);
        $data = is_array($data) ? $data : [];
        $documentType = $data['document_type'] ?? null;

        return [
            'id' => $row->id,
            'delivery_id' => (int) $row->delivery_id, 'signal_id' => (int) $row->signal_id,
            'owner_company_id' => (int) $row->owner_company_id,
            'vehicle_profile_id' => (int) $row->vehicle_profile_id, 'asset_id' => (int) $row->asset_id,
            'kind' => $row->kind, 'stage' => $row->stage, 'repeat_slot' => (int) $row->repeat_slot,
            ...PreventiveReminderNotification::presentation($row->kind, $row->stage),
            'as_of_date' => $this->date($data['as_of_date'] ?? null),
            'document_type' => $row->kind !== 'service' && in_array($documentType, MaintenanceDocumentRequirement::TYPES, true)
                ? $documentType : null,
            'target_date' => $this->date($data['target_date'] ?? null),
            'read_at' => $row->read_at === null ? null : $this->timestamp($row->read_at),
            'created_at' => $this->timestamp($row->created_at),
        ];
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || (int) $parts[1] < 1000 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    private function timestamp(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }

    private function success(array $data, array $meta = []): JsonResponse
    {
        return ApiResponse::success($data, meta: $meta + [
            'scope' => 'own_recipient_history', 'evaluation_basis' => 'recorded_delivery_not_current_eligibility',
        ])->header('Cache-Control', 'private, no-store');
    }
}
