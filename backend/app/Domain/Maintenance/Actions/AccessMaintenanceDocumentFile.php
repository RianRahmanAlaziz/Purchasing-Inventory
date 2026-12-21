<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceDocumentFileEvent;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Support\InspectMaintenanceDocumentFile;
use App\Domain\Maintenance\Support\MaintenanceDocumentFileStorage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Owns the outer DB transaction. Filesystem is not transactional: compensate
 * known rollbacks, preserve uncertain commits for manual reconciliation.
 */
final class AccessMaintenanceDocumentFile
{
    public function __construct(
        private readonly InspectMaintenanceDocumentFile $inspect,
        private readonly MaintenanceDocumentFileStorage $storage,
    ) {}

    /** @return array{row:MaintenanceDocumentFile,replayed:bool} */
    public function upload(int $versionId, UploadedFile $upload, User $actor): array
    {
        $this->requireTopLevel();
        $initial = $this->initial($versionId, $actor, 'uploadDocumentFile');
        abort_unless((int) $initial->submitted_by === (int) $actor->id, 403);
        $payload = $this->inspect->inspect($upload);
        $key = 'files/'.Str::uuid().'.'.$payload['extension'];
        $created = false;
        $readyToCommit = false;

        try {
            return DB::transaction(function () use ($initial, $actor, $payload, $key, &$created, &$readyToCommit): array {
                [$asset, $req, $doc, $fresh] = $this->locked($initial, $actor, 'uploadDocumentFile');
                abort_unless((int) $doc->submitted_by === (int) $fresh->id, 403);
                $existing = $doc->file()->lockForUpdate()->first();
                if ($existing !== null) {
                    if ((int) $existing->uploaded_by !== (int) $fresh->id
                        || $existing->mime_type !== $payload['mime_type']
                        || $existing->size_bytes !== $payload['size_bytes']
                        || ! hash_equals($existing->sha256, $payload['sha256'])) {
                        throw new MaintenanceDocumentFileException('file_already_bound', 409, 'Versi dokumen sudah memiliki file berbeda.');
                    }
                    // Replay is allowed after decision, but never repairs
                    // missing/corrupted bytes or fabricates an audit event.
                    $this->storage->verifiedBytes($existing);
                    if (! $existing->events()->where('event', 'uploaded')->where('actor_id', $fresh->id)->exists()) {
                        throw new MaintenanceDocumentFileException('upload_audit_missing', 409, 'Histori upload tidak konsisten.');
                    }

                    return ['row' => $existing, 'replayed' => true];
                }

                if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
                    || (int) $doc->owner_company_id !== (int) $asset->company_id
                    || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null
                    || $doc->decision()->lockForUpdate()->first() !== null) {
                    throw new MaintenanceDocumentFileException('version_not_uploadable', 409, 'Versi dokumen tidak dapat menerima file.');
                }
                $at = CarbonImmutable::now('UTC')->startOfSecond();
                if ($doc->created_at->greaterThan($at) || $req->created_at->greaterThan($doc->created_at)) {
                    throw new MaintenanceDocumentFileException('version_not_uploadable', 409, 'Histori versi dokumen tidak konsisten.');
                }

                $this->storage->write($key, $payload['bytes'], $created);
                $file = new MaintenanceDocumentFile();
                $file->forceFill([
                    'requirement_id' => $req->id, 'document_version_id' => $doc->id,
                    'storage_key' => $key, 'mime_type' => $payload['mime_type'],
                    'size_bytes' => $payload['size_bytes'], 'sha256' => $payload['sha256'],
                    'uploaded_by' => $fresh->id, 'created_at' => $at,
                ])->save();
                $this->storage->verifiedBytes($file);
                $this->event($file, $fresh, 'uploaded', 'file_stored');
                $readyToCommit = true;

                return ['row' => $file, 'replayed' => false];
            }, attempts: 1);
        } catch (Throwable $cause) {
            if ($created) {
                // No automatic delete after an ambiguous commit failure. On
                // callback failure, only clean our exclusive file after a
                // confirmed rollback and an authoritative metadata check.
                $cleaned = false;
                if (! $readyToCommit && DB::transactionLevel() === 0) {
                    try {
                        if (! DB::connection()->getPdo()->inTransaction()
                            && ! MaintenanceDocumentFile::query()->useWritePdo()->where('storage_key', $key)->exists()) {
                            $cleaned = $this->storage->deleteUncommitted($key);
                        }
                    } catch (Throwable) {
                        // Database may be unavailable; retain the object.
                    }
                }
                if (! $cleaned) {
                    Log::warning('Maintenance file requires orphan reconciliation.', ['storage_key' => $key, 'document_version_id' => $versionId]);
                }
            }
            throw $cause;
        }
    }

    public function download(int $versionId, User $actor): Response
    {
        $this->requireTopLevel();
        $initial = $this->initial($versionId, $actor, 'downloadDocumentFile');
        $result = DB::transaction(function () use ($initial, $actor): array {
            [, , $doc, $fresh] = $this->locked($initial, $actor, 'downloadDocumentFile');
            $file = $doc->file()->lockForUpdate()->first();
            if ($file === null) {
                throw new MaintenanceDocumentFileException('file_missing', 404, 'Berkas tidak tersedia.');
            }
            try {
                if (! $file->events()->where('event', 'uploaded')->where('actor_id', $file->uploaded_by)->exists()) {
                    throw new MaintenanceDocumentFileException('upload_audit_missing', 409, 'Histori upload tidak konsisten.');
                }
                $bytes = $this->storage->verifiedBytes($file);
            } catch (MaintenanceDocumentFileException $exception) {
                // Return error from transaction; throw only after audit commits.
                $this->event($file, $fresh, 'download_failed', $exception->reasonCode);

                return ['error' => $exception];
            }
            $this->event($file, $fresh, 'download_authorized', 'integrity_verified');

            return ['bytes' => $bytes, 'file' => $file];
        }, attempts: 1);
        if (isset($result['error'])) {
            throw $result['error'];
        }
        $file = $result['file'];
        $name = 'maintenance-document-'.$file->document_version_id.'.'.MaintenanceDocumentFile::EXTENSIONS[$file->mime_type];

        return new Response($result['bytes'], 200, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    private function requireTopLevel(): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new LogicException('Akses file maintenance membutuhkan transaksi tingkat teratas.');
        }
    }

    private function initial(int $id, User $actor, string $ability): MaintenanceDocumentVersion
    {
        $doc = MaintenanceDocumentVersion::query()->with('requirement.vehicleProfile')->findOrFail($id);
        Gate::forUser($actor)->authorize($ability, $doc->requirement->vehicleProfile);

        return $doc;
    }

    private function locked(MaintenanceDocumentVersion $initial, User $actor, string $ability): array
    {
        // Shared order for future document decisions: Asset -> Profile ->
        // Requirement -> Version -> actor -> File/Decision.
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->requirement->vehicleProfile->asset_id);
        $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->requirement->vehicle_profile_id);
        $req = MaintenanceDocumentRequirement::query()->lockForUpdate()->findOrFail($initial->requirement_id);
        $doc = MaintenanceDocumentVersion::query()->lockForUpdate()->findOrFail($initial->id);
        if ((int) $profile->asset_id !== (int) $asset->id || (int) $req->vehicle_profile_id !== (int) $profile->id
            || (int) $doc->requirement_id !== (int) $req->id) {
            throw new MaintenanceDocumentFileException('version_scope_changed', 409, 'Relasi versi dokumen berubah.');
        }
        $profile->setRelation('asset', $asset);
        $fresh = User::query()->sharedLock()->findOrFail($actor->id);
        Gate::forUser($fresh)->authorize($ability, $profile);

        return [$asset, $req, $doc, $fresh];
    }

    private function event(MaintenanceDocumentFile $file, User $actor, string $event, string $reason): void
    {
        $row = new MaintenanceDocumentFileEvent();
        $row->forceFill([
            'file_id' => $file->id, 'actor_id' => $actor->id, 'event' => $event,
            'upload_slot' => $event === 'uploaded' ? 1 : null,
            'reason_code' => $reason, 'created_at' => CarbonImmutable::now('UTC')->startOfSecond(),
        ])->save();
    }
}
