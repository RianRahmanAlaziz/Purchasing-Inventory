<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Internal local own-intake only. Never bind to a generic CRUD endpoint. */
final class CreateLocalMaintenanceRequest
{
    public static function rules(): array
    {
        return [
            'asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reported_asset_text' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'description' => ['required', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ];
    }

    /** @return array{row:MaintenanceRequest,replayed:bool} */
    public function create(array $data, User $actor): array
    {
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize('create', MaintenanceRequest::class);
        // Reject actor/source/company/status/number and all other unknown keys.
        foreach (['reported_asset_text', 'description'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        if (array_key_exists('asset_id', $data) && $data['asset_id'] !== null && ! is_int($data['asset_id'])) {
            throw ValidationException::withMessages(['asset_id' => ['ID aset harus integer.']]);
        }
        $data = OperationalCalendarInput::validate($data, self::rules());
        $assetId = $data['asset_id'] ?? null;
        $text = $data['reported_asset_text'] ?? null;
        $text = $text === '' ? null : $text;
        if ($assetId === null && $text === null) {
            throw ValidationException::withMessages(['reported_asset_text' => ['Deskripsikan aset yang belum teridentifikasi.']]);
        }
        $ability = $assetId === null ? 'create' : 'createLinked';
        Gate::forUser($fresh)->authorize($ability, MaintenanceRequest::class);
        $key = strtolower($data['idempotency_key']);
        $description = $data['description'];
        $actorId = (int) $fresh->id;
        $fingerprint = hash('sha256', json_encode([
            'maintenance-request:local-own:v1', $actorId, $assetId, $text, $description,
        ], JSON_THROW_ON_ERROR));

        $write = function (bool $replayOnly) use ($assetId, $text, $description, $actorId, $ability, $key, $fingerprint): ?array {
            // Asset -> company -> actor -> request. Actor lock serializes
            // local submissions by this user even for unidentified assets.
            $asset = $assetId === null ? null : MaintenanceAsset::query()->sharedLock()->find($assetId);
            if ($assetId !== null && $asset === null) {
                throw ValidationException::withMessages(['asset_id' => ['Aset tidak tersedia.']]);
            }
            $companyId = $asset === null ? null : (int) $asset->company_id;
            if ($companyId !== null) {
                Company::query()->sharedLock()->findOrFail($companyId);
            }
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize($ability, MaintenanceRequest::class);
            if ($asset !== null) {
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $asset->company_id);
            }

            $existing = MaintenanceRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->recorded_by !== $actorId
                    || (int) $existing->requester_id !== $actorId
                    || $existing->source_system !== 'local'
                    || $existing->external_namespace !== null || $existing->external_ref !== null
                    || $existing->reported_requester !== null
                    || ! hash_equals($existing->fingerprint, $fingerprint)
                    || ($existing->reported_asset_id === null ? null : (int) $existing->reported_asset_id) !== $assetId
                    || ($existing->reported_company_id === null ? null : (int) $existing->reported_company_id) !== $companyId
                    || $existing->reported_asset_text !== $text || $existing->description !== $description) {
                    // No existing request ID, actor or payload disclosed.
                    throw new MaintenanceRequestConflict('Identitas pengajuan sudah digunakan atau tidak konsisten.');
                }

                // Acknowledge the original report, not a new assertion of
                // current asset activity or workflow approval.
                return ['row' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($asset !== null && ! $asset->is_active) {
                throw ValidationException::withMessages(['asset_id' => ['Aset tidak aktif.']]);
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $request = new MaintenanceRequest;
            $request->forceFill([
                // Provisional opaque server number; no approved sequence
                // format or company code is implied.
                'request_no' => 'MR-'.Str::ulid(),
                'source_system' => 'local',
                'requester_id' => $actorId, 'recorded_by' => $actorId,
                'reported_asset_id' => $assetId, 'reported_company_id' => $companyId,
                'reported_asset_text' => $text, 'description' => $description,
                'reported_at' => $at, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            return ['row' => $request->refresh(), 'replayed' => false];
        };

        try {
            return DB::transaction(fn () => $write(false), attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // An independent actor may race for the same globally unique
            // key. Re-read only after the failed transaction rolled back;
            // no retry of an unrelated number/constraint collision.
            $result = DB::transaction(fn () => $write(true), attempts: 3);
            if ($result !== null) {
                return $result;
            }

            throw $exception;
        }
    }
}
