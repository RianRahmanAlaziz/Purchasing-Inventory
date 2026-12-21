<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceLeaseFile;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\InspectMaintenanceDocumentFile;
use App\Domain\Maintenance\Support\MaintenanceDocumentFileStorage;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ManageMaintenanceLeases
{
    private const PREFIX = 'maintenance.leases.';

    public function __construct(
        private readonly InspectMaintenanceDocumentFile $inspect,
        private readonly MaintenanceDocumentFileStorage $storage
    ) {}

    public function create(array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'company_id' => ['required', 'integer', 'min:1'],
            'asset_id' => ['nullable', 'integer', 'min:1'],
            'location' => ['required', 'string', 'max:255'],
            'provider' => ['required', 'string', 'max:255'],
            'agreement_no' => ['nullable', 'string', 'max:120'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/D'],
            'terms' => ['required', 'array', 'list', 'min:1', 'max:120'],
            'terms.*' => ['required', 'array:due_date,amount'],
            'terms.*.due_date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'terms.*.amount' => [
                'nullable',
                'string',
                'regex:/^(0|[1-9][0-9]{0,15})(\.[0-9]{1,2})?$/D',
            ],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $companyId = (int) $data['company_id'];

        $payload = [
            'company_id' => $companyId,
            'asset_id' => isset($data['asset_id'])
                ? (int) $data['asset_id']
                : null,
            'location' => trim($data['location']),
            'provider' => trim($data['provider']),
            'agreement_no' => isset($data['agreement_no'])
                ? trim($data['agreement_no'])
                : null,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'currency' => $data['currency'] ?? 'IDR',
        ];

        if ($payload['location'] === '' || $payload['provider'] === '') {
            throw ValidationException::withMessages([
                'location' => 'Lokasi dan penyedia sewa wajib diisi.',
            ]);
        }

        $terms = array_map(static fn (array $term): array => [
            'due_date' => $term['due_date'],
            'amount' => $term['amount'] ?? null,
        ], $data['terms']);

        usort(
            $terms,
            static fn (array $a, array $b): int => strcmp($a['due_date'], $b['due_date'])
        );

        $key = strtolower($data['idempotency_key']);

        $fingerprint = $this->hash([
            'lease:create',
            (int) $actor->id,
            $payload,
            $terms,
        ]);

        return $this->write(function () use (
            $companyId,
            $actor,
            $payload,
            $terms,
            $key,
            $fingerprint
        ): array {
            $asset = $payload['asset_id'] === null
                ? null
                : MaintenanceAsset::query()
                    ->sharedLock()->findOrFail($payload['asset_id']);

            Company::query()->sharedLock()->findOrFail($companyId);

            $fresh = User::query()->lockForUpdate()->findOrFail($actor->id);

            $this->authorize($fresh, $companyId, 'create');

            $prior = DB::table('maintenance_leases')
                ->where('idempotency_key', $key)
                ->lockForUpdate()->first();

            if ($prior !== null) {
                abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409);

                return $this->result($this->leaseData($prior), true);
            }

            if ($asset !== null) {
                abort_unless(
                    $asset->is_active
                        && (int) $asset->company_id === $companyId
                        && in_array($asset->asset_type, ['building', 'facility'], true),
                    422
                );
            }

            $id = DB::table('maintenance_leases')->insertGetId([
                ...$payload,
                'lease_no' => 'LS-'.Str::ulid(),
                'created_by' => $fresh->id,
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
                'created_at' => now('UTC'),
            ]);

            foreach ($terms as $index => $term) {
                DB::table('maintenance_lease_terms')->insert([
                    'lease_id' => $id,
                    'sequence_no' => $index + 1,
                    ...$term,
                ]);
            }

            return $this->result(
                $this->leaseData($this->find($id)),
                false
            );
        });
    }

    public function index(array $filters, User $actor): array
    {
        $companyId = (int) $filters['company_id'];

        $this->authorize($actor, $companyId, 'view');

        $page = DB::table('maintenance_leases')
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        return [
            'data' => $page->getCollection()
                ->map(fn ($row) => $this->publicRow($row))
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
        $lease = $this->find($id);

        $this->authorize($actor, (int) $lease->company_id, 'view');

        return $this->leaseData($lease);
    }

    public function due(array $filters, User $actor): array
    {
        $companyId = (int) $filters['company_id'];

        $this->authorize($actor, $companyId, 'view');

        $today = CarbonImmutable::now('Asia/Jakarta');
        $from = $filters['from'] ?? $today->startOfMonth()->toDateString();
        $to = $filters['to'] ?? $today->endOfMonth()->toDateString();

        abort_if($to < $from, 422, 'Rentang tanggal tidak valid.');

        $page = DB::table('maintenance_lease_terms as t')
            ->join('maintenance_leases as l', 'l.id', '=', 't.lease_id')
            ->where('l.company_id', $companyId)
            ->whereBetween('t.due_date', [$from, $to])
            ->select([
                't.id as term_id',
                't.lease_id',
                't.sequence_no',
                't.due_date',
                't.amount',
                'l.currency',
                'l.lease_no',
                'l.location',
                'l.provider',
            ])
            ->selectSub(
                DB::table('maintenance_lease_monitor_events as e')
                    ->selectRaw('MAX(e.created_at)')
                    ->whereColumn('e.term_id', 't.id')
                    ->where('e.event_type', 'checked'),
                'last_checked_at'
            )
            ->orderBy('t.due_date')
            ->orderBy('t.id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        return [
            'data' => $page->getCollection()->map(
                fn ($row) => (array) $row + [
                    'date_passed' => $row->due_date < $today->toDateString(),
                ]
            )->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public function monitor(int $id, int $termId, array $input, User $actor): array
    {
        $data = OperationalCalendarInput::validate($input, [
            'event_type' => ['required', 'in:checked,reminder'],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
            'recipient' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $note = trim($data['note']);
        $recipient = trim($data['recipient'] ?? '');

        abort_if(mb_strlen($note) < 5, 422);

        if ($data['event_type'] === 'reminder') {
            abort_if($recipient === '', 422, 'Penerima reminder wajib diisi.');
        }

        $recipient = $recipient === '' ? null : $recipient;
        $key = strtolower($data['idempotency_key']);

        $fingerprint = $this->hash([
            'lease:monitor',
            $id,
            $termId,
            (int) $actor->id,
            $data['event_type'],
            $note,
            $recipient,
        ]);

        return $this->write(function () use (
            $id,
            $termId,
            $actor,
            $data,
            $note,
            $recipient,
            $key,
            $fingerprint
        ): array {
            [$lease, $fresh] = $this->locked($id, $actor, 'monitor');

            $term = DB::table('maintenance_lease_terms')
                ->where('lease_id', $lease->id)
                ->where('id', $termId)
                ->lockForUpdate()->first();

            abort_if($term === null, 404);

            $prior = DB::table('maintenance_lease_monitor_events')
                ->where('idempotency_key', $key)
                ->lockForUpdate()->first();

            if ($prior !== null) {
                abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409);

                return $this->result($this->publicRow($prior), true);
            }

            $eventId = DB::table('maintenance_lease_monitor_events')->insertGetId([
                'term_id' => $termId,
                'actor_id' => $fresh->id,
                'event_type' => $data['event_type'],
                'period_month' => CarbonImmutable::now('Asia/Jakarta')->format('Y-m'),
                'note' => $note,
                'recipient' => $recipient,
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
                'created_at' => now('UTC'),
            ]);

            $event = DB::table('maintenance_lease_monitor_events')
                ->where('id', $eventId)->first();

            return $this->result($this->publicRow($event), false);
        });
    }

    public function history(int $id, int $termId, User $actor): array
    {
        $lease = $this->find($id);
        $this->authorize($actor, (int) $lease->company_id, 'view');

        abort_unless(
            DB::table('maintenance_lease_terms')
                ->where('lease_id', $id)->where('id', $termId)->exists(),
            404
        );

        $page = DB::table('maintenance_lease_monitor_events')
            ->where('term_id', $termId)
            ->orderByDesc('id')
            ->paginate(25);

        return [
            'data' => $page->getCollection()
                ->map(fn ($event) => $this->publicRow($event))->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public function upload(int $id, UploadedFile $file, string $key, User $actor): array
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new LogicException('Upload membutuhkan transaksi tingkat teratas.');
        }

        $lease = $this->find($id);
        $this->authorize($actor, (int) $lease->company_id, 'files.upload');

        $payload = $this->inspect->inspect($file);
        $key = strtolower($key);
        $storageKey = 'files/'.Str::uuid().'.'.$payload['extension'];

        $created = false;
        $readyToCommit = false;

        try {
            return DB::transaction(function () use (
                $id,
                $actor,
                $payload,
                $key,
                $storageKey,
                &$created,
                &$readyToCommit
            ): array {
                [$lease, $fresh] = $this->locked($id, $actor, 'files.upload');

                $prior = MaintenanceLeaseFile::query()
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()->first();

                if ($prior !== null) {
                    abort_unless(
                        (int) $prior->lease_id === $id
                            && (int) $prior->uploaded_by === (int) $fresh->id
                            && $prior->mime_type === $payload['mime_type']
                            && $prior->size_bytes === $payload['size_bytes']
                            && hash_equals($prior->sha256, $payload['sha256']),
                        409
                    );

                    $this->storage->verifiedBytes($prior);

                    return $this->result($prior->toArray(), true);
                }

                abort_if(
                    MaintenanceLeaseFile::query()->where('lease_id', $id)->count() >= 10,
                    409,
                    'Batas dokumen kontrak tercapai.'
                );

                $this->storage->write($storageKey, $payload['bytes'], $created);

                $row = new MaintenanceLeaseFile;

                $row->forceFill([
                    'lease_id' => $lease->id,
                    'uploaded_by' => $fresh->id,
                    'storage_key' => $storageKey,
                    'mime_type' => $payload['mime_type'],
                    'size_bytes' => $payload['size_bytes'],
                    'sha256' => $payload['sha256'],
                    'idempotency_key' => $key,
                    'created_at' => now('UTC'),
                ])->save();

                $this->storage->verifiedBytes($row);

                $readyToCommit = true;

                return $this->result($row->refresh()->toArray(), false);
            }, attempts: 1);
        } catch (Throwable $cause) {
            if ($created) {
                $cleaned = false;

                if (! $readyToCommit && DB::transactionLevel() === 0) {
                    try {
                        if (
                            ! DB::connection()->getPdo()->inTransaction()
                            && ! MaintenanceLeaseFile::query()
                                ->useWritePdo()
                                ->where('storage_key', $storageKey)->exists()
                        ) {
                            $cleaned = $this->storage->deleteUncommitted($storageKey);
                        }
                    } catch (Throwable) {
                        // Preserve when the commit outcome cannot be verified.
                    }
                }

                if (! $cleaned) {
                    Log::warning('Lease file requires orphan reconciliation.', [
                        'storage_key' => $storageKey,
                        'lease_id' => $id,
                    ]);
                }
            }

            if ($cause instanceof UniqueConstraintViolationException) {
                abort(409, 'Idempotency key sudah digunakan.');
            }

            throw $cause;
        }
    }

    public function download(int $id, int $fileId, User $actor): Response
    {
        $result = DB::transaction(function () use ($id, $fileId, $actor): array {
            [, $fresh] = $this->locked($id, $actor, 'files.download');

            $file = MaintenanceLeaseFile::query()
                ->where('lease_id', $id)->findOrFail($fileId);

            return [
                'file' => $file,
                'bytes' => $this->storage->verifiedBytes($file),
                'actor_id' => $fresh->id,
            ];
        }, attempts: 1);

        $file = $result['file'];

        $extension = MaintenanceDocumentFile::EXTENSIONS[$file->mime_type];

        Log::info('Maintenance lease download authorized.', [
            'lease_id' => $id,
            'file_id' => $fileId,
            'actor_id' => $result['actor_id'],
        ]);

        return new Response($result['bytes'], 200, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => 'attachment; filename="lease-'.$id.'-'.$fileId.'.'.$extension.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    private function authorize(User $actor, int $companyId, string $permission): void
    {
        abort_unless(
            $actor->is_active
                && $actor->roles()->where('guard_name', 'web')->exists()
                && $actor->can(self::PREFIX.'view')
                && $actor->can(self::PREFIX.$permission)
                && app(ResolveMaintenanceCompanyScope::class)->allows($actor, $companyId),
            403
        );
    }

    private function locked(int $id, User $actor, string $permission): array
    {
        $hint = $this->find($id);

        Company::query()->sharedLock()->findOrFail($hint->company_id);

        $fresh = User::query()->lockForUpdate()->findOrFail($actor->id);

        $lease = $this->find($id, true);

        $this->authorize($fresh, (int) $lease->company_id, $permission);

        return [$lease, $fresh];
    }

    private function find(int $id, bool $lock = false): stdClass
    {
        $query = DB::table('maintenance_leases')->where('id', $id);

        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        abort_if($row === null, 404);

        return $row;
    }

    private function leaseData(stdClass $lease): array
    {
        return $this->publicRow($lease) + [
            'terms' => DB::table('maintenance_lease_terms')
                ->where('lease_id', $lease->id)
                ->orderBy('sequence_no')->get()->all(),
            'files' => MaintenanceLeaseFile::query()
                ->where('lease_id', $lease->id)
                ->orderBy('id')->get()->toArray(),
        ];
    }

    private function publicRow(stdClass $row): array
    {
        $data = (array) $row;

        unset($data['idempotency_key'], $data['fingerprint']);

        return $data;
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function result(array $data, bool $replayed): array
    {
        return ['data' => $data, 'replayed' => $replayed];
    }

    private function write(callable $callback): array
    {
        try {
            return DB::transaction($callback, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            abort(409, 'Konflik idempotency key.');
        }
    }
}
