<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvidence;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Domain\Maintenance\Queries\VisibleAssignedMaintenanceWorkOrders;
use App\Domain\Maintenance\Support\InspectMaintenanceDocumentFile;
use App\Domain\Maintenance\Support\MaintenanceDocumentFileStorage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AccessMaintenanceWorkOrderEvidence
{
    public const MAX_FILES = 20;

    public function __construct(
        private readonly InspectMaintenanceDocumentFile $inspect,
        private readonly MaintenanceDocumentFileStorage $storage,
    ) {}

    public function upload(string $id, UploadedFile $upload, int $expectedSequence, string $key, User $actor): array
    {
        $this->requireTopLevel();
        Gate::forUser($actor)->authorize('uploadEvidence', MaintenanceWorkOrder::class);
        $payload = $this->inspect->inspect($upload);
        $key = strtolower($key);
        $storageKey = 'files/'.Str::uuid().'.'.$payload['extension'];
        $created = false;
        $readyToCommit = false;

        try {
            return DB::transaction(function () use ($id, $actor, $payload, $expectedSequence, $key, $storageKey, &$created, &$readyToCommit): array {
                [$wo, $state, $fresh] = $this->locked($id, $actor, 'uploadEvidence');
                if (! in_array($state['status'], ['in_progress', 'completed'], true)) {
                    $this->conflict('Work Order tidak dapat menerima bukti pekerjaan.');
                }
                $existing = MaintenanceWorkOrderEvidence::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ((int) $existing->work_order_id !== (int) $wo->id
                        || (int) $existing->uploaded_by !== (int) $fresh->id
                        || $existing->sequence_no !== $expectedSequence
                        || $existing->mime_type !== $payload['mime_type'] || $existing->size_bytes !== $payload['size_bytes']
                        || ! hash_equals($existing->sha256, $payload['sha256'])) {
                        $this->conflict('Identitas bukti pekerjaan sudah digunakan.');
                    }
                    $this->storage->verifiedBytes($existing);

                    return ['row' => $existing, 'replayed' => true];
                }
                if ($expectedSequence !== $state['sequence_no']) {
                    $this->conflict('Urutan Work Order telah berubah.');
                }
                if (MaintenanceWorkOrderEvidence::query()->where('work_order_id', $wo->id)->count() >= self::MAX_FILES) {
                    $this->conflict('Batas jumlah bukti pekerjaan tercapai.');
                }
                $this->storage->write($storageKey, $payload['bytes'], $created);
                $file = new MaintenanceWorkOrderEvidence;
                $file->forceFill([
                    'work_order_id' => $wo->id, 'sequence_no' => $expectedSequence, 'uploaded_by' => $fresh->id,
                    'storage_key' => $storageKey, 'mime_type' => $payload['mime_type'],
                    'size_bytes' => $payload['size_bytes'], 'sha256' => $payload['sha256'],
                    'idempotency_key' => $key, 'created_at' => CarbonImmutable::now('UTC')->startOfSecond(),
                ])->save();
                $this->storage->verifiedBytes($file);
                $readyToCommit = true;

                return ['row' => $file->refresh(), 'replayed' => false];
            }, attempts: 1);
        } catch (Throwable $cause) {
            if ($created) {
                $cleaned = false;
                if (! $readyToCommit && DB::transactionLevel() === 0) {
                    try {
                        if (! DB::connection()->getPdo()->inTransaction()
                            && ! MaintenanceWorkOrderEvidence::query()->useWritePdo()->where('storage_key', $storageKey)->exists()) {
                            $cleaned = $this->storage->deleteUncommitted($storageKey);
                        }
                    } catch (Throwable) {
                        // Preserve files if the outcome cannot be established.
                    }
                }
                if (! $cleaned) {
                    Log::warning('Maintenance WO evidence requires orphan reconciliation.', [
                        'storage_key' => $storageKey, 'work_order_id' => $id,
                    ]);
                }
            }
            if ($cause instanceof UniqueConstraintViolationException) {
                $this->conflict('Identitas bukti pekerjaan sudah digunakan; ulangi permintaan.');
            }
            throw $cause;
        }
    }

    public function listing(string $id, User $actor): array
    {
        return DB::transaction(function () use ($id, $actor): array {
            [$wo] = $this->locked($id, $actor, 'viewEvidence');

            // New uploads are bounded per WO, no unbounded file collection.
            return MaintenanceWorkOrderEvidence::query()->where('work_order_id', $wo->id)
                ->orderBy('id')->limit(self::MAX_FILES + 1)->get()->map(fn ($file) => $this->metadata($file))->all();
        }, attempts: 1);
    }

    public function download(string $id, string $evidence, User $actor): Response
    {
        $result = DB::transaction(function () use ($id, $evidence, $actor): array {
            [$wo, , $fresh] = $this->locked($id, $actor, 'viewEvidence');
            $file = MaintenanceWorkOrderEvidence::query()->where('work_order_id', $wo->id)->findOrFail($evidence);
            $bytes = $this->storage->verifiedBytes($file);

            return ['bytes' => $bytes, 'file' => $file, 'actor_id' => $fresh->id];
        }, attempts: 1);
        $file = $result['file'];
        Log::info('Maintenance WO evidence download authorized.', [
            'actor_id' => $result['actor_id'], 'work_order_id' => $file->work_order_id, 'evidence_id' => $file->id,
        ]);
        $name = 'work-order-evidence-'.$file->id.'.'.MaintenanceDocumentFile::EXTENSIONS[$file->mime_type];

        return new Response($result['bytes'], 200, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    public function metadata(MaintenanceWorkOrderEvidence $file): array
    {
        return [
            'id' => (int) $file->id, 'work_order_id' => (int) $file->work_order_id,
            'sequence_no' => $file->sequence_no, 'uploaded_by' => (int) $file->uploaded_by,
            'mime_type' => $file->mime_type, 'size_bytes' => $file->size_bytes,
            'created_at' => $file->created_at->toISOString(),
        ];
    }

    private function locked(string $id, User $actor, string $ability): array
    {
        // Same lock order subset as cancellation: actor -> parent -> ledgers/WO.
        // File evidence does not mutate or recertify the asset master.
        $fresh = User::query()->lockForUpdate()->find($actor->id);
        abort_if($fresh === null, 403);
        $gate = Gate::forUser($fresh);
        $gate->authorize($ability, MaintenanceWorkOrder::class);
        $hint = MaintenanceWorkOrder::query()->findOrFail($id);
        abort_if($hint->request_id === null, 404);
        $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
        $at = CarbonImmutable::now('UTC');
        $requestState = app(ResolveMaintenanceRequestState::class)->resolve($parent, $at, lockForUpdate: true);
        $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($id);
        $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at, lockForUpdate: true);
        $global = $ability === 'viewEvidence' && $gate->allows('viewAny', MaintenanceWorkOrder::class)
            && app(ResolveMaintenanceCompanyScope::class)->allows($fresh, (int) $wo->company_id);
        if ($parent->source_system !== 'local' || $parent->requester_id === null
            || (int) $parent->requester_id !== (int) $parent->recorded_by
            || (int) $wo->request_id !== (int) $parent->id || $wo->work_type !== 'corrective'
            || $requestState['status'] === 'unknown' || $state['status'] === 'unknown') {
            abort(404);
        }
        if (! $global && (! $gate->allows('viewAssigned', MaintenanceWorkOrder::class) || ! in_array($state['status'], VisibleAssignedMaintenanceWorkOrders::ACTIVE_STATUSES, true)
            || $state['assignee_id'] !== (int) $fresh->id)) {
            abort(404);
        }

        return [$wo, $state, $fresh];
    }

    private function requireTopLevel(): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new LogicException('Upload bukti pekerjaan membutuhkan transaksi tingkat teratas.');
        }
    }

    private function conflict(string $message): never
    {
        throw new MaintenanceDocumentFileException('work_order_evidence_conflict', 409, $message);
    }
}
