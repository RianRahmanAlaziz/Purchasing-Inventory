<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheckDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Periodic observations are independent of document approval and validity. */
final class ManageDocumentChecks
{
    public function __construct(private readonly ResolveDocumentMonitoring $monitor) {}

    public static function submissionRules(): array
    {
        return [
            'rule_version_id' => ['required', 'integer', 'min:1'],
            'document_version_id' => ['present', 'nullable', 'integer', 'min:1'],
            'check_date' => ['required', 'string', 'date_format:Y-m-d'],
            'result' => ['required', 'string', 'in:satisfactory,issues_found,unable_to_verify'],
            'evidence_reference' => ['required', 'string', 'max:1000'],
            'notes' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    public static function decisionRules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }

    /** @return array{row:MaintenanceDocumentCheck,replayed:bool} */
    public function submit(int $requirementId, array $data, User $actor): array
    {
        $initial = MaintenanceDocumentRequirement::query()->with('vehicleProfile')->findOrFail($requirementId);
        Gate::forUser($actor)->authorize('submitDocumentCheck', $initial->vehicleProfile);
        foreach (['evidence_reference', 'notes'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $data = OperationalCalendarInput::validate($data, self::submissionRules());
        $payload = [
            'rule_version_id' => (int) $data['rule_version_id'],
            'document_version_id' => $data['document_version_id'] === null ? null : (int) $data['document_version_id'],
            'check_date' => $data['check_date'], 'result' => $data['result'],
            'evidence_reference' => $data['evidence_reference'], 'notes' => $data['notes'],
        ];
        if ($payload['result'] === 'satisfactory' && $payload['document_version_id'] === null) {
            throw ValidationException::withMessages(['document_version_id' => ['Pemeriksaan tanpa temuan wajib merujuk dokumen terverifikasi.']]);
        }
        $key = strtolower($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([(int) $actor->id, $requirementId, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $write = function () use ($initial, $actor, $payload, $key, $fingerprint): array {
            [$asset, $profile, $req] = $this->lockRequirement($initial);
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('submitDocumentCheck', $profile);
            $this->authorizeLinked($fresh, $profile, $payload['document_version_id']);
            $existing = MaintenanceDocumentCheck::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->requirement_id !== (int) $req->id
                    || (int) $existing->checked_by !== (int) $fresh->id
                    || ! hash_equals((string) $existing->fingerprint, $fingerprint)) {
                    throw new DocumentWorkflowConflict('Idempotency key telah digunakan untuk pemeriksaan berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $this->assertEligible($asset);
            $this->assertObservation($req, $profile, $payload, $at, $at);
            $row = new MaintenanceDocumentCheck();
            $row->forceFill($payload + [
                'requirement_id' => $req->id, 'checked_by' => $fresh->id, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction($write, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062
                || ! str_contains($exception->getMessage(), 'md_check_idempotency_uq')) {
                throw $exception;
            }

            return DB::transaction($write, attempts: 3);
        }
    }

    /** @return array{row:MaintenanceDocumentCheckDecision,replayed:bool} */
    public function decide(int $checkId, bool $approve, array $data, User $actor): array
    {
        $initial = MaintenanceDocumentCheck::query()->with('requirement.vehicleProfile')->findOrFail($checkId);
        Gate::forUser($actor)->authorize('decideDocumentCheck', $initial->requirement->vehicleProfile);
        $data = OperationalCalendarInput::validate($data, self::decisionRules());
        $outcome = $approve ? 'approved' : 'rejected';

        return DB::transaction(function () use ($initial, $actor, $approve, $data, $outcome): array {
            [$asset, $profile, $req] = $this->lockRequirement($initial->requirement);
            $check = MaintenanceDocumentCheck::query()->lockForUpdate()->findOrFail($initial->id);
            if ((int) $check->requirement_id !== (int) $req->id) {
                throw new DocumentWorkflowConflict('Relasi pemeriksaan berubah.');
            }
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('decideDocumentCheck', $profile);
            if ($approve) {
                $this->authorizeLinked($fresh, $profile, $check->document_version_id);
            }
            if ((int) $check->checked_by === (int) $fresh->id) {
                throw new AuthorizationException('Petugas tidak boleh memutuskan pemeriksaannya sendiri.');
            }
            $existing = $check->decision()->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->decided_by !== (int) $fresh->id || $existing->decision !== $outcome
                    || $existing->reason !== $data['reason']) {
                    throw new DocumentWorkflowConflict('Pemeriksaan sudah memiliki keputusan final berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($check->created_at->greaterThan($at) || $check->created_at->lessThan($req->created_at)) {
                throw new DocumentWorkflowConflict('Histori pemeriksaan tidak konsisten.');
            }
            if ($approve) {
                $this->assertEligible($asset);
                $this->assertObservation($req, $profile, [
                    'rule_version_id' => (int) $check->rule_version_id,
                    'document_version_id' => $check->document_version_id === null ? null : (int) $check->document_version_id,
                    'check_date' => $check->check_date->toDateString(), 'result' => $check->result,
                    'evidence_reference' => $check->evidence_reference, 'notes' => $check->notes,
                ], CarbonImmutable::instance($check->created_at), $at);
            }
            $decision = new MaintenanceDocumentCheckDecision();
            $decision->forceFill([
                'requirement_id' => $req->id, 'check_id' => $check->id,
                'checked_by' => $check->checked_by, 'decision' => $outcome,
                'decided_by' => $fresh->id, 'decided_at' => $at, 'reason' => $data['reason'],
            ])->save();

            return ['row' => $decision->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    private function authorizeLinked(User $user, MaintenanceVehicleProfile $profile, mixed $id): void
    {
        if ($id !== null) {
            Gate::forUser($user)->authorize('downloadDocumentFile', $profile);
        }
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

    private function assertObservation(MaintenanceDocumentRequirement $req, MaintenanceVehicleProfile $profile, array $data, CarbonImmutable $recorded, CarbonImmutable $at): void
    {
        $day = $data['check_date'];
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $day) !== 1
            || (int) substr($day, 0, 4) < 1000
            || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))
            || $day > $recorded->setTimezone('Asia/Jakarta')->toDateString()) {
            throw ValidationException::withMessages(['check_date' => ['Tanggal pemeriksaan aktual tidak valid atau berada di masa depan.']]);
        }
        if (! in_array($data['result'], MaintenanceDocumentCheck::RESULTS, true)
            || trim((string) $data['evidence_reference']) === '' || trim((string) $data['notes']) === '') {
            throw new DocumentWorkflowConflict('Hasil atau bukti pemeriksaan tidak konsisten.');
        }
        // Date-only observations: use end of actual WIB day, capped at
        // recording time; later approvals cannot retrospectively supply proof.
        $observed = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'Asia/Jakarta')->endOfDay()->startOfSecond()->utc();
        if ($observed->greaterThan($recorded)) {
            $observed = $recorded;
        }
        if ($req->created_at->greaterThan($observed)) {
            throw new DocumentWorkflowConflict('Requirement belum tersedia pada tanggal pemeriksaan.');
        }
        $historical = $this->monitor->resolve($profile, $req->document_type, $observed);
        $current = $this->monitor->resolve($profile, $req->document_type, $at);
        if ($historical['applicability'] !== 'required' || $current['applicability'] !== 'required'
            || (int) $historical['effective_rule_id'] !== $data['rule_version_id']) {
            throw new DocumentWorkflowConflict('Aturan wajib pemeriksaan tidak sesuai tanggal aktual.');
        }
        $today = $at->setTimezone('Asia/Jakarta')->toDateString();
        if ($req->ruleVersions()->where('effective_from', '>', $day)->where('effective_from', '<=', $today)
            ->where('applicability', '<>', 'required')->whereHas('decision', fn ($q) => $q->where('decision', 'approved')
                ->where('decided_at', '<=', $at->utc()->toDateTimeString()))->exists()) {
            throw new DocumentWorkflowConflict('Kewajiban berubah sejak pemeriksaan. Diperlukan pemeriksaan baru.');
        }
        $validity = $historical['validity']['status'];
        if ($data['document_version_id'] !== null
            && ((int) $historical['document_version_id'] !== $data['document_version_id']
                || in_array($validity, ['unknown', 'missing', 'not_yet_valid', 'not_required'], true))) {
            throw new DocumentWorkflowConflict('Dokumen tidak terverifikasi atau bukan versi yang berlaku saat pemeriksaan.');
        }
        if ($data['result'] === 'satisfactory' && ($data['document_version_id'] === null
            || ! in_array($validity, ['valid', 'expiring_soon', 'expires_today'], true))) {
            throw new DocumentWorkflowConflict('Pemeriksaan tanpa temuan memerlukan dokumen yang masih berlaku.');
        }
        // Do not introduce ambiguous same-day observations or replace a
        // newer baseline with an older approval. Pending/rejected do not count.
        $approved = $req->checks()->whereHas('decision', fn ($q) => $q->where('decision', 'approved'))
            ->with('decision')->lockForUpdate()->get();
        foreach ($approved as $old) {
            if ($old->created_at->greaterThan($old->decision->decided_at)
                || $old->decision->decided_at->greaterThan($at)
                || (int) $old->checked_by === (int) $old->decision->decided_by
                || $old->check_date->toDateString() >= $day) {
                throw new DocumentWorkflowConflict('Pemeriksaan terverifikasi sudah ada pada tanggal yang sama atau lebih baru, atau histori tidak konsisten.');
            }
        }
    }
}
