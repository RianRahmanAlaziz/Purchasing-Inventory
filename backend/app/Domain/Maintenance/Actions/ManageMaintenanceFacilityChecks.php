<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ManageMaintenanceFacilityChecks
{
    private const PREFIX = 'maintenance.facility-checks.';

    private const TABLE = 'maintenance_facility_checks';

    private const EVENTS = 'maintenance_facility_check_events';

    private const FOLLOWUPS = 'maintenance_facility_followups';

    public function schedule(array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'company_id' => ['required', 'integer', 'min:1'],
            'asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'assigned_to' => ['required', 'integer', 'min:1'],
            'check_type' => ['required', 'in:cleanliness,building_condition'],
            'location' => ['required', 'string', 'max:200'],
            'scheduled_on' => ['required', 'date_format:Y-m-d'],
            'checklist' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'checklist.*' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $data['location'] = trim($data['location']);
        $data['checklist'] = array_map('trim', $data['checklist']);
        $data['asset_id'] = isset($data['asset_id'])
            ? (int) $data['asset_id']
            : null;

        if (
            $data['location'] === ''
            || in_array('', $data['checklist'], true)
            || count(array_unique($data['checklist'])) !== count($data['checklist'])
        ) {
            throw ValidationException::withMessages([
                'checklist' => 'Lokasi dan checklist harus valid serta tidak duplikat.',
            ]);
        }

        $key = strtolower($data['idempotency_key']);
        $companyId = (int) $data['company_id'];

        $date = CarbonImmutable::parse(
            $data['scheduled_on'],
            'Asia/Jakarta'
        );

        $weekly = $data['check_type'] === 'cleanliness';

        $start = $weekly
            ? $date->startOfWeek()
            : $date->startOfQuarter();

        $end = $weekly
            ? $start->addDays(6)
            : $start->addMonths(3)->subDay();

        $fingerprint = $this->fingerprint([
            'schedule',
            (int) $actor->id,
            $companyId,
            $data['asset_id'],
            (int) $data['assigned_to'],
            $data['check_type'],
            $data['location'],
            $data['scheduled_on'],
            $data['checklist'],
        ]);

        return $this->write(function () use (
            $actor,
            $companyId,
            $data,
            $key,
            $fingerprint,
            $start,
            $end
        ): array {
            $this->coordinate();

            $asset = $data['asset_id'] === null
                ? null
                : MaintenanceAsset::query()
                    ->sharedLock()
                    ->findOrFail($data['asset_id']);

            Company::query()->sharedLock()->findOrFail($companyId);

            $users = User::query()
                ->whereIn('id', [$actor->id, $data['assigned_to']])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $fresh = $users->get($actor->id);
            $assignee = $users->get($data['assigned_to']);

            abort_unless($fresh instanceof User, 403);

            $this->authorize($fresh, $companyId, 'schedule');
            $this->authorize($fresh, $companyId, 'view');

            $prior = DB::table(self::TABLE)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($prior !== null) {
                abort_unless(
                    hash_equals($prior->fingerprint, $fingerprint),
                    409
                );

                return $this->receipt($prior, true);
            }

            abort_unless($assignee instanceof User, 422);

            $this->authorize($assignee, $companyId, 'inspect');

            abort_unless(
                $assignee->can(self::PREFIX.'view')
                    || $assignee->can(self::PREFIX.'view-assigned'),
                422,
                'Petugas belum memiliki izin membaca inspeksi.'
            );

            if ($asset !== null) {
                $this->validateAsset($asset, $companyId);
            }

            $checkId = DB::table(self::TABLE)->insertGetId([
                'check_no' => 'FC-'.Str::ulid(),
                'company_id' => $companyId,
                'asset_id' => $data['asset_id'],
                'assigned_to' => $assignee->id,
                'created_by' => $fresh->id,
                'check_type' => $data['check_type'],
                'location' => $data['location'],
                'scheduled_on' => $data['scheduled_on'],
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'checklist' => json_encode(
                    $data['checklist'],
                    JSON_THROW_ON_ERROR
                ),
                'status' => 'scheduled',
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
                'created_at' => now(),
            ]);

            return $this->receipt($this->find($checkId), false);
        });
    }

    public function complete(int $id, array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'results' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'results.*' => ['required', 'array:item_no,outcome,note'],
            'results.*.item_no' => ['required', 'integer', 'min:1', 'distinct'],
            'results.*.outcome' => ['required', 'in:pass,fail'],
            'results.*.note' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $results = array_map(static fn (array $row): array => [
            'item_no' => (int) $row['item_no'],
            'outcome' => $row['outcome'],
            'note' => trim($row['note'] ?? ''),
        ], $data['results']);

        usort(
            $results,
            static fn (array $a, array $b): int => $a['item_no'] <=> $b['item_no']
        );

        foreach ($results as $result) {
            if ($result['outcome'] === 'fail' && $result['note'] === '') {
                throw ValidationException::withMessages([
                    'results' => 'Temuan tidak lulus wajib memiliki catatan.',
                ]);
            }
        }

        return $this->finish(
            $id,
            $actor,
            'complete',
            strtolower($data['idempotency_key']),
            $results,
            null
        );
    }

    public function cancel(int $id, array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        return $this->finish(
            $id,
            $actor,
            'cancel',
            strtolower($data['idempotency_key']),
            null,
            $data['reason']
        );
    }

    private function finish(
        int $id,
        User $actor,
        string $operation,
        string $key,
        ?array $results,
        ?string $reason
    ): array {
        $fingerprint = $this->fingerprint([
            $operation,
            $id,
            (int) $actor->id,
            $results,
            $reason,
        ]);

        return $this->write(function () use (
            $id,
            $actor,
            $operation,
            $key,
            $results,
            $reason,
            $fingerprint
        ): array {
            $this->coordinate();

            $hint = $this->find($id);
            $companyId = (int) $hint->company_id;

            Company::query()->sharedLock()->findOrFail($companyId);

            $fresh = User::query()->lockForUpdate()->findOrFail($actor->id);
            $check = $this->find($id, true);

            $this->assertVisible($fresh, $check);

            if ($operation === 'complete') {
                $this->authorize($fresh, $companyId, 'inspect');

                abort_unless(
                    (int) $check->assigned_to === (int) $fresh->id,
                    403
                );
            } else {
                $this->authorize($fresh, $companyId, 'view');
                $this->authorize($fresh, $companyId, 'cancel');
            }

            $prior = DB::table(self::EVENTS)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($prior !== null) {
                abort_unless(
                    hash_equals($prior->fingerprint, $fingerprint),
                    409
                );

                return $this->receipt($check, true);
            }

            abort_unless($check->status === 'scheduled', 409);

            abort_if(
                DB::table(self::EVENTS)->where('check_id', $id)->exists(),
                409,
                'Histori inspeksi tidak konsisten.'
            );

            if ($operation === 'complete') {
                $checklist = json_decode(
                    $check->checklist,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                if (array_column($results, 'item_no') !== range(1, count($checklist))) {
                    throw ValidationException::withMessages([
                        'results' => 'Seluruh item checklist wajib diperiksa.',
                    ]);
                }
            }

            DB::table(self::EVENTS)->insert([
                'check_id' => $id,
                'actor_id' => $fresh->id,
                'event_type' => $operation,
                'results' => $results === null
                    ? null
                    : json_encode($results, JSON_THROW_ON_ERROR),
                'reason' => $reason,
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
                'created_at' => now(),
            ]);

            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => $operation === 'complete'
                    ? 'completed'
                    : 'cancelled',
            ]);

            return $this->receipt($this->find($id), false);
        });
    }

    public function followup(int $id, array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'item_no' => ['required', 'integer', 'min:1'],
            'asset_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $key = strtolower($data['idempotency_key']);
        $itemNo = (int) $data['item_no'];
        $assetId = (int) $data['asset_id'];

        $fingerprint = $this->fingerprint([
            'followup',
            $id,
            $itemNo,
            $assetId,
            (int) $actor->id,
        ]);

        return $this->write(function () use (
            $id,
            $actor,
            $key,
            $itemNo,
            $assetId,
            $fingerprint
        ): array {
            $this->coordinate();

            $hint = $this->find($id);

            $asset = MaintenanceAsset::query()
                ->sharedLock()
                ->findOrFail($assetId);

            Company::query()
                ->sharedLock()
                ->findOrFail($hint->company_id);

            $fresh = User::query()
                ->lockForUpdate()
                ->findOrFail($actor->id);

            $check = $this->find($id, true);

            $this->authorize($fresh, (int) $check->company_id, 'view');
            $this->authorize($fresh, (int) $check->company_id, 'followup');

            $this->validateAsset($asset, (int) $check->company_id);

            abort_unless(
                $check->asset_id === null
                    || (int) $check->asset_id === $assetId,
                409,
                'Aset tindak lanjut harus sesuai inspeksi.'
            );

            $prior = DB::table(self::FOLLOWUPS)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($prior !== null) {
                abort_unless(
                    hash_equals($prior->fingerprint, $fingerprint),
                    409
                );

                return [
                    'data' => ['request_id' => (int) $prior->request_id],
                    'replayed' => true,
                ];
            }

            abort_unless($check->status === 'completed', 409);

            $event = DB::table(self::EVENTS)
                ->where('check_id', $id)
                ->where('event_type', 'complete')
                ->lockForUpdate()
                ->first();

            abort_unless($event !== null, 409);

            $results = collect(json_decode(
                $event->results,
                true,
                512,
                JSON_THROW_ON_ERROR
            ));

            $finding = $results->firstWhere('item_no', $itemNo);

            abort_unless(
                $finding !== null && $finding['outcome'] === 'fail',
                422,
                'Tindak lanjut hanya untuk temuan tidak lulus.'
            );

            abort_if(
                DB::table(self::FOLLOWUPS)
                    ->where('check_id', $id)
                    ->where('item_no', $itemNo)
                    ->exists(),
                409,
                'Temuan sudah memiliki Maintenance Request.'
            );

            $checklist = json_decode(
                $check->checklist,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            // Gunakan workflow Maintenance Request existing.
            $request = app(CreateLocalMaintenanceRequest::class)->create([
                'asset_id' => $assetId,
                'description' => implode("\n", [
                    'Referensi inspeksi: '.$check->check_no,
                    'Lokasi: '.$check->location,
                    'Checklist: '.$checklist[$itemNo - 1],
                    'Temuan: '.$finding['note'],
                ]),
                'idempotency_key' => $key,
            ], $fresh);

            DB::table(self::FOLLOWUPS)->insert([
                'check_id' => $id,
                'item_no' => $itemNo,
                'request_id' => $request['row']->id,
                'created_by' => $fresh->id,
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
                'created_at' => now(),
            ]);

            return [
                'data' => ['request_id' => (int) $request['row']->id],
                'replayed' => false,
            ];
        });
    }

    public function index(array $filters, User $actor): array
    {
        $companyId = (int) $filters['company_id'];

        $this->assertScope($actor, $companyId);

        $global = $actor->can(self::PREFIX.'view');

        abort_unless(
            $global || $actor->can(self::PREFIX.'view-assigned'),
            403
        );

        $page = DB::table(self::TABLE)
            ->where('company_id', $companyId)
            ->when(! $global, fn ($query) => $query->where('assigned_to', $actor->id))
            ->when(isset($filters['check_type']), fn ($query) => $query->where('check_type', $filters['check_type']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderByDesc('scheduled_on')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        return [
            'data' => $page->getCollection()
                ->map(fn ($check) => $this->publicRow($check))
                ->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public function show(int $id, User $actor): array
    {
        $check = $this->find($id);

        $this->assertVisible($actor, $check);

        $data = $this->publicRow($check);

        $event = DB::table(self::EVENTS)
            ->where('check_id', $id)
            ->first();

        $data['result'] = $event === null ? null : [
            'actor_id' => $event->actor_id,
            'event_type' => $event->event_type,
            'results' => $event->results === null
                ? null
                : json_decode($event->results, true, 512, JSON_THROW_ON_ERROR),
            'reason' => $event->reason,
            'created_at' => $event->created_at,
        ];

        $data['followups'] = DB::table(self::FOLLOWUPS)
            ->where('check_id', $id)
            ->orderBy('item_no')
            ->get(['item_no', 'request_id', 'created_at'])
            ->map(function ($row) use ($actor, $check): array {
                $result = (array) $row;

                if (Gate::forUser($actor)->allows(
                    'viewAny',
                    MaintenanceWorkOrder::class
                )) {
                    $result['work_orders'] = MaintenanceWorkOrder::query()
                        ->where('request_id', $row->request_id)
                        ->where('company_id', $check->company_id)
                        ->get(['id', 'work_order_no'])
                        ->toArray();
                }

                return $result;
            })->all();

        return $data;
    }

    private function validateAsset(MaintenanceAsset $asset, int $companyId): void
    {
        abort_unless(
            $asset->is_active
                && (int) $asset->company_id === $companyId
                && in_array($asset->asset_type, ['building', 'facility'], true),
            422,
            'Aset fasilitas tidak valid untuk PT tersebut.'
        );
    }

    private function assertScope(User $actor, int $company): void
    {
        abort_unless(
            $actor->is_active
                && $actor->roles()->where('guard_name', 'web')->exists()
                && app(ResolveMaintenanceCompanyScope::class)
                    ->allows($actor, $company),
            403
        );
    }

    private function authorize(User $actor, int $company, string $ability): void
    {
        $this->assertScope($actor, $company);

        abort_unless($actor->can(self::PREFIX.$ability), 403);
    }

    private function assertVisible(User $actor, stdClass $check): void
    {
        $this->assertScope($actor, (int) $check->company_id);

        abort_unless(
            $actor->can(self::PREFIX.'view')
                || (
                    $actor->can(self::PREFIX.'view-assigned')
                    && (int) $check->assigned_to === (int) $actor->id
                ),
            403
        );
    }

    private function find(int $id, bool $lock = false): stdClass
    {
        $query = DB::table(self::TABLE)->where('id', $id);

        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        abort_if($row === null, 404);

        return $row;
    }

    private function publicRow(stdClass $check): array
    {
        $data = (array) $check;

        unset($data['idempotency_key'], $data['fingerprint']);

        $data['checklist'] = json_decode(
            $check->checklist,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $data['is_overdue'] = $check->status === 'scheduled'
            && $check->scheduled_on
            < CarbonImmutable::now('Asia/Jakarta')->toDateString();

        return $data;
    }

    private function receipt(stdClass $check, bool $replayed): array
    {
        return [
            'data' => $this->publicRow($check),
            'replayed' => $replayed,
        ];
    }

    private function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function coordinate(): void
    {
        if (config('asset_integration.conflict_guard_enabled', false)) {
            app(AssetTransactionCoordinator::class)->acquire();
        }
    }

    private function write(callable $callback): array
    {
        try {
            return DB::transaction($callback, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            abort(409, 'Konflik identitas atau idempotency key.');
        }
    }
}
