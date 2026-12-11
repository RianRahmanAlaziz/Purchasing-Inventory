<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\EvaluateDocumentValidity;
use App\Domain\Maintenance\Support\MaintenanceDocumentFileStorage;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ManageDocumentEvidence
{
    public function __construct(
        private readonly EvaluateDocumentValidity $evaluate,
        private readonly MaintenanceDocumentFileStorage $storage,
    ) {}

    public static function submissionRules(): array
    {
        return [
            'change_kind' => ['required', 'string', 'in:initial,renewal,correction'],
            'previous_version_id' => ['present', 'nullable', 'integer', 'min:1'],
            'document_holder_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:160'],
            'issued_on' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'valid_from' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'expires_on' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'valid_from_at_utc' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d H:i:s'],
            'valid_from_timezone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'expires_at_utc' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d H:i:s'],
            'expiry_timezone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'evidence_reference' => ['required', 'string', 'max:1000'],
            'notes' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    public static function decisionRules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }

    /** @return array{row:MaintenanceDocumentVersion,replayed:bool} */
    public function submit(int $requirementId, array $data, User $actor): array
    {
        $initial = MaintenanceDocumentRequirement::query()->with('vehicleProfile')->findOrFail($requirementId);
        Gate::forUser($actor)->authorize('submitDocumentEvidence', $initial->vehicleProfile);
        foreach (['document_holder_name', 'document_number', 'evidence_reference', 'notes'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
                if ($data[$field] === '' && in_array($field, ['document_holder_name', 'document_number'], true)) {
                    $data[$field] = null;
                }
            }
        }
        $data = OperationalCalendarInput::validate($data, self::submissionRules());
        $payload = [];
        foreach (array_keys(self::submissionRules()) as $field) {
            if ($field !== 'idempotency_key') {
                $payload[$field] = $data[$field] ?? null;
            }
        }
        $payload['previous_version_id'] = $payload['previous_version_id'] === null ? null : (int) $payload['previous_version_id'];
        $this->validateDates($payload, false);
        if (($payload['change_kind'] === 'initial') !== ($payload['previous_version_id'] === null)) {
            throw ValidationException::withMessages(['previous_version_id' => ['Referensi versi sebelumnya tidak sesuai jenis pengajuan.']]);
        }

        $key = strtolower($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([(int) $actor->id, $requirementId, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $write = function () use ($initial, $actor, $payload, $key, $fingerprint): array {
            [$asset, $profile, $req] = $this->lockRequirement($initial);
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('submitDocumentEvidence', $profile);
            $existing = MaintenanceDocumentVersion::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->requirement_id !== (int) $req->id
                    || (int) $existing->submitted_by !== (int) $fresh->id
                    || ! hash_equals((string) $existing->fingerprint, $fingerprint)) {
                    throw new DocumentWorkflowConflict('Idempotency key telah digunakan untuk pengajuan berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }

            $this->assertEligible($asset);
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($req->created_at->greaterThan($at)) {
                throw new DocumentWorkflowConflict('Histori requirement tidak konsisten.');
            }
            $this->assertIssued($payload, $at);
            $previous = $this->approvedTail($req, $at);
            $this->assertSuccessor($payload, $previous, $at, null);
            $row = new MaintenanceDocumentVersion();
            $row->forceFill($payload + [
                'requirement_id' => $req->id, 'owner_company_id' => $asset->company_id,
                'submitted_by' => $fresh->id, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction($write, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062
                || ! str_contains($exception->getMessage(), 'md_doc_idempotency_uq')) {
                throw $exception;
            }

            return DB::transaction($write, attempts: 3);
        }
    }

    /** @return array{row:MaintenanceDocumentDecision,replayed:bool} */
    public function decide(int $versionId, bool $approve, array $data, User $actor): array
    {
        $initial = MaintenanceDocumentVersion::query()->with('requirement.vehicleProfile')->findOrFail($versionId);
        Gate::forUser($actor)->authorize('decideDocumentEvidence', $initial->requirement->vehicleProfile);
        if ($approve) {
            Gate::forUser($actor)->authorize('downloadDocumentFile', $initial->requirement->vehicleProfile);
        }
        $data = OperationalCalendarInput::validate($data, self::decisionRules());
        $outcome = $approve ? 'approved' : 'rejected';

        return DB::transaction(function () use ($initial, $actor, $approve, $outcome, $data): array {
            [$asset, $profile, $req] = $this->lockRequirement($initial->requirement);
            $doc = MaintenanceDocumentVersion::query()->lockForUpdate()->findOrFail($initial->id);
            if ((int) $doc->requirement_id !== (int) $req->id) {
                throw new DocumentWorkflowConflict('Relasi versi dokumen berubah.');
            }
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('decideDocumentEvidence', $profile);
            if ($approve) {
                Gate::forUser($fresh)->authorize('downloadDocumentFile', $profile);
            }
            if ((int) $doc->submitted_by === (int) $fresh->id) {
                throw new AuthorizationException('Pengaju tidak boleh memutuskan pengajuannya sendiri.');
            }
            $existing = $doc->decision()->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->decided_by !== (int) $fresh->id || $existing->decision !== $outcome
                    || $existing->reason !== $data['reason']) {
                    throw new DocumentWorkflowConflict('Dokumen sudah memiliki keputusan final berbeda.');
                }
                // Replay acknowledges the historical decision, not a fresh integrity attestation.
                return ['row' => $existing, 'replayed' => true];
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($doc->created_at->greaterThan($at) || $doc->created_at->lessThan($req->created_at)) {
                throw new DocumentWorkflowConflict('Histori pengajuan tidak konsisten.');
            }
            if ($approve) {
                $this->assertEligible($asset);
                if ((int) $doc->owner_company_id !== (int) $asset->company_id) {
                    throw new DocumentWorkflowConflict('PT pemilik berubah. Dokumen memerlukan rekonsiliasi.');
                }
                $payload = $this->snapshot($doc);
                $this->validateDates($payload, true);
                $this->assertIssued($payload, $at);
                $previous = $this->approvedTail($req, $at);
                $this->assertSuccessor($payload, $previous, CarbonImmutable::instance($doc->created_at), (int) $doc->id);

                $file = $doc->file()->lockForUpdate()->first();
                if ($file === null || (int) $file->uploaded_by !== (int) $doc->submitted_by
                    || $file->created_at->lessThan($doc->created_at) || $file->created_at->greaterThan($at)) {
                    throw new DocumentWorkflowConflict('File bukti yang sah belum tersedia.');
                }
                $upload = $file->events()->where('event', 'uploaded')->lockForUpdate()->first();
                if ($upload === null || (int) $upload->actor_id !== (int) $file->uploaded_by
                    || $upload->upload_slot !== 1 || $upload->reason_code !== 'file_stored'
                    || $upload->created_at->lessThan($file->created_at) || $upload->created_at->greaterThan($at)) {
                    throw new DocumentWorkflowConflict('Histori upload tidak konsisten.');
                }
                try {
                    $this->storage->verifiedBytes($file);
                } catch (MaintenanceDocumentFileException $exception) {
                    // Keep transport/storage failure distinct from invalid evidence.
                    if ($exception->httpStatus === 503) {
                        throw $exception;
                    }
                    throw new DocumentWorkflowConflict('Integritas file bukti tidak dapat diverifikasi.', 0, $exception);
                }
            }
            $decision = new MaintenanceDocumentDecision();
            $decision->forceFill([
                'requirement_id' => $req->id, 'document_version_id' => $doc->id,
                'submitted_by' => $doc->submitted_by, 'decision' => $outcome,
                'decided_by' => $fresh->id, 'decided_at' => $at, 'reason' => $data['reason'],
            ])->save();

            return ['row' => $decision->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    private function lockRequirement(MaintenanceDocumentRequirement $initial): array
    {
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->vehicleProfile->asset_id);
        $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->vehicle_profile_id);
        $req = MaintenanceDocumentRequirement::query()->lockForUpdate()->findOrFail($initial->id);
        if ((int) $profile->asset_id !== (int) $asset->id || (int) $req->vehicle_profile_id !== (int) $profile->id) {
            throw new DocumentWorkflowConflict('Relasi requirement berubah.');
        }
        $profile->setRelation('asset', $asset);

        return [$asset, $profile, $req];
    }

    private function assertEligible(MaintenanceAsset $asset): void
    {
        if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
            || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
            throw new DocumentWorkflowConflict('Aset atau PT pemilik tidak valid.');
        }
    }

    private function validateDates(array $payload, bool $complete): void
    {
        foreach (['issued_on', 'valid_from', 'expires_on'] as $field) {
            $date = $payload[$field];
            if ($date !== null && (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1
                || (int) substr($date, 0, 4) < 1000
                || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
                throw ValidationException::withMessages([$field => ['Tanggal aktual tidak valid.']]);
            }
        }
        foreach ([
            ['valid_from', 'valid_from_at_utc', 'valid_from_timezone'],
            ['expires_on', 'expires_at_utc', 'expiry_timezone'],
        ] as [$date, $instant, $zone]) {
            if ($payload[$instant] === null && $payload[$zone] === null) {
                continue;
            }
            if ($payload[$date] === null || $payload[$instant] === null || $payload[$zone] === null
                || ! in_array($payload[$zone], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
                || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})\z/', $payload[$instant], $parts) !== 1
                || (int) substr($parts[1], 0, 4) < 1000
                || ! checkdate((int) substr($parts[1], 5, 2), (int) substr($parts[1], 8, 2), (int) substr($parts[1], 0, 4))
                || (int) $parts[2] > 23 || (int) $parts[3] > 59 || (int) $parts[4] > 59
                || CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $payload[$instant], 'UTC')->setTimezone($payload[$zone])->toDateString() !== $payload[$date]) {
                throw ValidationException::withMessages([$instant => ['Tanggal, waktu UTC dan zona sumber harus konsisten.']]);
            }
        }
        if ($payload['valid_from'] === null || $payload['expires_on'] === null) {
            if ($complete) {
                throw new DocumentWorkflowConflict('Tanggal mulai dan akhir aktual wajib diverifikasi sebelum approval.');
            }

            return;
        }
        $assessment = $this->evaluate->evaluate(['applicability' => 'required', 'expiry_warning_days' => 0],
            $payload, null, CarbonImmutable::now('UTC'))['validity'];
        if ($assessment['status'] === 'unknown') {
            throw ValidationException::withMessages(['expires_on' => ['Rentang masa berlaku aktual tidak valid.']]);
        }
    }

    private function assertIssued(array $payload, CarbonImmutable $at): void
    {
        if ($payload['issued_on'] !== null && $payload['issued_on'] > $at->setTimezone('Asia/Jakarta')->toDateString()) {
            throw ValidationException::withMessages(['issued_on' => ['Tanggal terbit tidak boleh berada di masa depan.']]);
        }
    }

    private function snapshot(MaintenanceDocumentVersion $doc): array
    {
        return [
            'change_kind' => $doc->change_kind, 'previous_version_id' => $doc->previous_version_id,
            'issued_on' => $doc->issued_on?->toDateString(),
            'valid_from' => $doc->valid_from?->toDateString(), 'expires_on' => $doc->expires_on?->toDateString(),
            'valid_from_at_utc' => $doc->valid_from_at_utc?->copy()->utc()->format('Y-m-d H:i:s'),
            'valid_from_timezone' => $doc->valid_from_timezone,
            'expires_at_utc' => $doc->expires_at_utc?->copy()->utc()->format('Y-m-d H:i:s'),
            'expiry_timezone' => $doc->expiry_timezone,
        ];
    }

    private function start(array $payload): ?CarbonImmutable
    {
        if ($payload['valid_from'] === null) {
            return null;
        }

        return $payload['valid_from_at_utc'] === null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $payload['valid_from'], 'Asia/Jakarta')->utc()
            : CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $payload['valid_from_at_utc'], 'UTC');
    }

    private function assertSuccessor(array $payload, ?MaintenanceDocumentVersion $previous, CarbonImmutable $created, ?int $id): void
    {
        if ($previous === null) {
            if ($payload['change_kind'] !== 'initial' || $payload['previous_version_id'] !== null) {
                throw new DocumentWorkflowConflict('Dokumen pertama harus menggunakan initial tanpa predecessor.');
            }

            return;
        }
        if (! in_array($payload['change_kind'], ['renewal', 'correction'], true)
            || (int) $payload['previous_version_id'] !== (int) $previous->id
            || $created->lessThan($previous->decision->decided_at)
            || ($id !== null && $id <= (int) $previous->id)) {
            throw new DocumentWorkflowConflict('Versi terakhir yang disetujui berubah. Ajukan ulang berdasarkan versi terakhir.');
        }
        $start = $this->start($payload);
        $prior = $this->start($this->snapshot($previous));
        if ($start !== null && ($prior === null
            || ($payload['change_kind'] === 'renewal' && ! $start->greaterThan($prior))
            || ($payload['change_kind'] === 'correction' && ! $start->equalTo($prior)))) {
            throw new DocumentWorkflowConflict('Urutan tanggal efektif tidak valid. Koreksi tanggal mulai membutuhkan rekonsiliasi.');
        }
    }

    private function approvedTail(MaintenanceDocumentRequirement $req, CarbonImmutable $at): ?MaintenanceDocumentVersion
    {
        $approved = $req->documentVersions()->reorder('id')->whereHas('decision', fn ($q) => $q->where('decision', 'approved'))
            ->with('decision')->lockForUpdate()->get();
        $previous = null;
        foreach ($approved as $doc) {
            $decision = $doc->decision;
            if ($doc->created_at->lessThan($req->created_at) || $doc->created_at->greaterThan($decision->decided_at)
                || $decision->decided_at->greaterThan($at) || (int) $doc->submitted_by === (int) $decision->decided_by) {
                throw new DocumentWorkflowConflict('Histori dokumen yang disetujui perlu rekonsiliasi.');
            }
            $snapshot = $this->snapshot($doc);
            try {
                $this->validateDates($snapshot, true);
            } catch (ValidationException | DocumentWorkflowConflict $exception) {
                throw new DocumentWorkflowConflict('Tanggal histori dokumen perlu rekonsiliasi.', 0, $exception);
            }
            $this->assertSuccessor($snapshot, $previous, CarbonImmutable::instance($doc->created_at), (int) $doc->id);
            $previous = $doc;
        }

        return $previous;
    }
}
