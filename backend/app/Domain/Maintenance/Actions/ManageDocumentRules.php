<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Immutable proposals and independent decisions. No document or check reset. */
final class ManageDocumentRules
{
    public static function proposalRules(): array
    {
        return [
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'applicability' => ['required', 'string', 'in:required,not_required,unknown'],
            'check_interval_months' => ['required', 'integer', 'between:1,65535'],
            'check_warning_days' => ['required', 'integer', 'between:0,65535'],
            'expiry_warning_days' => ['required', 'integer', 'between:0,65535'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence_reference' => ['sometimes', 'nullable', 'string', 'min:1', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    public static function decisionRules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }

    /** @return array{row:MaintenanceDocumentRuleVersion,replayed:bool} */
    public function propose(int $profileId, string $type, array $data, User $actor): array
    {
        $initial = MaintenanceVehicleProfile::query()->findOrFail($profileId);
        Gate::forUser($actor)->authorize('proposeDocumentRule', $initial);
        if (! in_array($type, MaintenanceDocumentRequirement::TYPES, true)) {
            throw ValidationException::withMessages(['document_type' => ['Jenis dokumen tidak didukung.']]);
        }
        if (isset($data['evidence_reference']) && is_string($data['evidence_reference'])) {
            $data['evidence_reference'] = trim($data['evidence_reference']);
            if ($data['evidence_reference'] === '') {
                $data['evidence_reference'] = null;
            }
        }
        $data = OperationalCalendarInput::validate($data, self::proposalRules());
        $payload = [
            'effective_from' => $data['effective_from'],
            'applicability' => $data['applicability'],
            'check_interval_months' => (int) $data['check_interval_months'],
            'check_warning_days' => (int) $data['check_warning_days'],
            'expiry_warning_days' => (int) $data['expiry_warning_days'],
            'reason' => $data['reason'],
            'evidence_reference' => $data['evidence_reference'] ?? null,
        ];
        $this->validatePayload($payload);
        $key = strtolower($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([(int) $actor->id, $profileId, $type, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $write = function () use ($initial, $type, $actor, $payload, $key, $fingerprint): array {
            [$asset, $profile] = $this->lockProfile($initial);
            $req = $profile->documentRequirements()->where('document_type', $type)->lockForUpdate()->first();
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('proposeDocumentRule', $profile);

            $existing = MaintenanceDocumentRuleVersion::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($req === null || (int) $existing->requirement_id !== (int) $req->id
                    || (int) $existing->proposed_by !== (int) $fresh->id
                    || ! hash_equals((string) $existing->fingerprint, $fingerprint)) {
                    throw new DocumentWorkflowConflict('Idempotency key telah digunakan untuk pengajuan berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }

            $this->assertEligible($asset);
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $this->assertFuture($payload['effective_from'], $at);
            if ($req === null) {
                $req = new MaintenanceDocumentRequirement();
                $req->forceFill([
                    'vehicle_profile_id' => $profile->id, 'document_type' => $type,
                    'created_by' => $fresh->id, 'created_at' => $at,
                ])->save();
            }
            if ($req->created_at->greaterThan($at)) {
                throw new DocumentWorkflowConflict('Histori requirement tidak konsisten.');
            }
            $this->assertAfterLatestApproved($req, $payload['effective_from'], $at);
            $row = new MaintenanceDocumentRuleVersion();
            $row->forceFill($payload + [
                'requirement_id' => $req->id, 'proposed_by' => $fresh->id, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction($write, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062
                || ! str_contains($exception->getMessage(), 'md_rule_idempotency_uq')) {
                throw $exception;
            }
            // A global UUID race on another profile: retry authoritative lookup.
            return DB::transaction($write, attempts: 3);
        }
    }

    /** @return array{row:MaintenanceDocumentRuleDecision,replayed:bool} */
    public function decide(int $ruleId, bool $approve, array $data, User $actor): array
    {
        $initial = MaintenanceDocumentRuleVersion::query()->with('requirement.vehicleProfile')->findOrFail($ruleId);
        Gate::forUser($actor)->authorize('decideDocumentRule', $initial->requirement->vehicleProfile);
        $data = OperationalCalendarInput::validate($data, self::decisionRules());
        $outcome = $approve ? 'approved' : 'rejected';

        return DB::transaction(function () use ($initial, $ruleId, $approve, $outcome, $data, $actor): array {
            [$asset, $profile] = $this->lockProfile($initial->requirement->vehicleProfile);
            $req = MaintenanceDocumentRequirement::query()->lockForUpdate()->findOrFail($initial->requirement_id);
            $rule = MaintenanceDocumentRuleVersion::query()->lockForUpdate()->findOrFail($ruleId);
            if ((int) $req->vehicle_profile_id !== (int) $profile->id || (int) $rule->requirement_id !== (int) $req->id) {
                throw new DocumentWorkflowConflict('Relasi aturan dokumen berubah.');
            }
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('decideDocumentRule', $profile);
            if ((int) $rule->proposed_by === (int) $fresh->id) {
                throw new AuthorizationException('Pengaju tidak boleh memutuskan pengajuannya sendiri.');
            }
            $existing = $rule->decision()->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->decided_by !== (int) $fresh->id || $existing->decision !== $outcome
                    || $existing->reason !== $data['reason']) {
                    throw new DocumentWorkflowConflict('Aturan sudah memiliki keputusan final berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($rule->created_at->greaterThan($at) || $rule->created_at->lessThan($req->created_at)) {
                throw new DocumentWorkflowConflict('Histori aturan dokumen tidak konsisten.');
            }
            $effective = $rule->effective_from->toDateString();
            if ($approve) {
                $this->assertEligible($asset);
                $this->assertFuture($effective, $at);
                $this->validatePayload($rule->only(['effective_from', 'applicability', 'check_interval_months',
                    'check_warning_days', 'expiry_warning_days', 'reason', 'evidence_reference']));
                $this->assertAfterLatestApproved($req, $effective, $at);
            }
            // Rejection can close a stale or inactive-asset proposal, without
            // changing the effective rule or creating an exemption.
            $decision = new MaintenanceDocumentRuleDecision();
            $decision->forceFill([
                'requirement_id' => $req->id, 'rule_version_id' => $rule->id,
                'proposed_by' => $rule->proposed_by, 'effective_from' => $effective,
                'decision' => $outcome, 'approved_slot' => $approve ? 1 : null,
                'decided_by' => $fresh->id, 'decided_at' => $at, 'reason' => $data['reason'],
            ])->save();

            return ['row' => $decision->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    private function lockProfile(MaintenanceVehicleProfile $initial): array
    {
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->asset_id);
        $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->id);
        if ((int) $profile->asset_id !== (int) $asset->id) {
            throw new DocumentWorkflowConflict('Relasi aset kendaraan berubah.');
        }
        $profile->setRelation('asset', $asset);

        return [$asset, $profile];
    }

    private function assertEligible(MaintenanceAsset $asset): void
    {
        if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
            || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
            throw new DocumentWorkflowConflict('Aset atau PT pemilik tidak valid.');
        }
    }

    private function validatePayload(array $payload): void
    {
        if ($payload['check_interval_months'] < 1 || $payload['check_interval_months'] > 65535
            || $payload['check_warning_days'] < 0 || $payload['check_warning_days'] > 65535
            || $payload['check_warning_days'] >= 28 * $payload['check_interval_months']) {
            throw ValidationException::withMessages(['check_warning_days' => ['Ambang pemeriksaan harus kurang dari 28 hari dikali interval bulan.']]);
        }
        if ($payload['expiry_warning_days'] < 0 || $payload['expiry_warning_days'] > 65535) {
            throw ValidationException::withMessages(['expiry_warning_days' => ['Ambang kedaluwarsa tidak valid.']]);
        }
        if (! in_array($payload['applicability'], ['required', 'not_required', 'unknown'], true)
            || mb_strlen(trim((string) $payload['reason'])) < 10 || mb_strlen((string) $payload['reason']) > 1000) {
            throw ValidationException::withMessages(['reason' => ['Aturan atau alasan tidak valid.']]);
        }
        if ($payload['applicability'] === 'not_required' && trim((string) $payload['evidence_reference']) === '') {
            throw ValidationException::withMessages(['evidence_reference' => ['Bukti pengecualian wajib diisi.']]);
        }
    }

    private function assertFuture(string $effective, CarbonImmutable $at): void
    {
        if ((int) substr($effective, 0, 4) < 1000 || $effective <= $at->setTimezone('Asia/Jakarta')->toDateString()) {
            throw new DocumentWorkflowConflict('Tanggal efektif harus setelah hari ini (WIB).');
        }
    }

    private function assertAfterLatestApproved(MaintenanceDocumentRequirement $req, string $effective, CarbonImmutable $at): void
    {
        // Include all approved future rules; do not insert a new effective
        // version behind an already accepted version.
        $approved = $req->ruleVersions()->whereHas('decision', fn ($q) => $q->where('decision', 'approved'))
            ->with('decision')->lockForUpdate()->get();
        foreach ($approved as $rule) {
            if ($rule->decision->decided_at->greaterThan($at)
                || $rule->created_at->lessThan($req->created_at)
                || $rule->created_at->greaterThan($rule->decision->decided_at)
                || (int) $rule->proposed_by === (int) $rule->decision->decided_by
                || $rule->decision->decided_at->copy()->setTimezone('Asia/Jakarta')->toDateString() >= $rule->effective_from->toDateString()) {
                throw new DocumentWorkflowConflict('Histori aturan yang disetujui perlu rekonsiliasi.');
            }
            if ($effective <= $rule->effective_from->toDateString()) {
                throw new DocumentWorkflowConflict('Tanggal efektif harus setelah versi terakhir yang disetujui.');
            }
        }
    }
}
