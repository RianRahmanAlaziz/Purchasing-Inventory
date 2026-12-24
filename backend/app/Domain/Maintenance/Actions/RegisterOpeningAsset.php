<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Domain\Maintenance\Queries\ListOpeningAssetCandidates;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class RegisterOpeningAsset
{
    public function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->hasAnyRole(['super_admin', 'hr'], 'web')
            && $actor->can('maintenance.assets.register-existing')
            && $actor->can('maintenance.assets.manage-all-companies')
            && $actor->can('maintenance.assets.view')
            && $actor->can('maintenance.assets.view-all-companies'), 403);
    }

    public function execute(array $input, User $actor): array
    {
        $this->authorize($actor);
        $data = [
            'method' => $input['method'],
            'company_id' => (int) $input['company_id'],
            'office_asset_id' => isset($input['office_asset_id']) ? (int) $input['office_asset_id'] : null,
            'legacy_reference' => isset($input['legacy_reference']) ? mb_strtoupper(trim($input['legacy_reference'])) : null,
            'asset_name' => trim($input['asset_name']),
            'asset_type' => $input['asset_type'],
            'serial_number' => isset($input['serial_number']) ? trim($input['serial_number']) : null,
            'location' => $input['location'] ?? null,
            'notes' => $input['notes'] ?? null,
            'acquired_on' => $input['acquired_on'] ?? null,
            'reason' => trim($input['reason']),
        ];
        $key = strtolower($input['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([$actor->id, $data], JSON_THROW_ON_ERROR));
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $scope->requireCompany($actor, $data['company_id']);

        try {
            return DB::transaction(function () use ($data, $actor, $key, $fingerprint, $scope): array {
                app(AssetTransactionCoordinator::class)->acquire();
                $actor = User::query()->findOrFail($actor->id);
                $this->authorize($actor);
                $company = Company::query()->lockForUpdate()->findOrFail($data['company_id']);
                $scope->requireCompany($actor, (int) $company->id);
                $office = null;
                if ($data['method'] === 'inventory') {
                    $office = OfficeAsset::query()->lockForUpdate()->findOrFail($data['office_asset_id']);
                    $scope->requireCompany($actor, (int) $office->company_id);
                }

                $prior = DB::table('maintenance_opening_registrations')->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($prior !== null) {
                    if ((int) $prior->registered_by !== (int) $actor->id
                        || (int) $prior->company_id !== (int) $company->id
                        || ! hash_equals($prior->request_fingerprint, $fingerprint)) {
                        throw new AssetRegistrationConflict('Idempotency key sudah digunakan untuk permintaan berbeda.');
                    }

                    return ['replayed' => true, 'data' => json_decode($prior->response_payload, true, 512, JSON_THROW_ON_ERROR)];
                }

                if ($office !== null) {
                    $candidate = app(ListOpeningAssetCandidates::class)->query($scope->requireIds($actor))
                        ->where('oa.id', $office->id)->where('sa.company_id', $company->id)->first();
                    if ($candidate === null) {
                        throw new AssetRegistrationConflict('Unit Inventory bukan kandidat aset existing yang valid atau sudah terdaftar.');
                    }
                }
                $serial = $office !== null ? $office->serial_number : $data['serial_number'];
                if ($serial !== null && trim($serial) !== '') {
                    $normalized = mb_strtolower(trim($serial));
                    if (DB::table('maintenance_assets')->whereRaw('LOWER(TRIM(serial_number)) = ?', [$normalized])->exists()
                        || ($office === null && DB::table('office_assets')->whereRaw('LOWER(TRIM(serial_number)) = ?', [$normalized])->exists())) {
                        throw new AssetRegistrationConflict('Identitas fisik sudah tercatat. Periksa aset existing sebelum registrasi.');
                    }
                }
                if ($data['legacy_reference'] !== null && (
                    DB::table('maintenance_opening_registrations')->where('company_id', $company->id)
                        ->where('legacy_reference', $data['legacy_reference'])->exists()
                    || DB::table('maintenance_assets')->where('asset_code', $data['legacy_reference'])->exists()
                    || DB::table('office_assets')->where('asset_code', $data['legacy_reference'])->exists()
                )) {
                    throw new AssetRegistrationConflict('Referensi aset sudah tercatat. Gunakan pengaitan aset Inventory bila tersedia.');
                }

                // Company row serializes initialization; existing GRN registration uses the same sequence.
                $now = now();
                $sequence = DB::table('maintenance_asset_sequences')->where('company_id', $company->id)->lockForUpdate()->first();
                if ($sequence === null) {
                    DB::table('maintenance_asset_sequences')->insert([
                        'company_id' => $company->id, 'prefix' => null, 'last_sequence' => 0,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $latest = DB::table('maintenance_assets')->where('company_id', $company->id)
                    ->orderByDesc('sequence_number')->lockForUpdate()->value('sequence_number');
                $last = max((int) ($sequence->last_sequence ?? 0), (int) ($latest ?? 0));
                if ($last >= PHP_INT_MAX) {
                    throw new AssetRegistrationConflict('Nomor urut aset sudah mencapai batas.');
                }
                $next = $last + 1;
                $code = $office?->asset_code ?? 'OA-'.$company->id.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
                if ($office === null && DB::table('office_assets')->where('asset_code', $code)->exists()) {
                    throw new AssetRegistrationConflict('Kode aset awal bertabrakan dengan Inventory.');
                }

                $asset = [
                    'company_id' => $company->id,
                    'sequence_number' => $next,
                    'asset_code' => $code,
                    'asset_name' => $data['asset_name'],
                    'asset_type' => $data['asset_type'],
                    'serial_number' => $serial,
                    'location' => $data['location'],
                    'notes' => $data['notes'],
                    'office_asset_id' => $office?->id,
                    'item_id' => $office?->item_id,
                    'registration_source' => 'legacy_manual',
                    'registered_by' => $actor->id,
                    'registered_at' => $now,
                    'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $id = DB::table('maintenance_assets')->insertGetId($asset);
                DB::table('maintenance_asset_sequences')->where('company_id', $company->id)->update([
                    'last_sequence' => $next, 'updated_at' => $now,
                ]);
                $response = [
                    'id' => $id, 'asset_code' => $code, 'company_id' => (int) $company->id,
                    'office_asset_id' => $office?->id, 'method' => $data['method'],
                    'legacy_reference' => $data['legacy_reference'],
                ];
                DB::table('maintenance_opening_registrations')->insert([
                    'asset_id' => $id, 'company_id' => $company->id, 'registered_by' => $actor->id,
                    'method' => $data['method'], 'legacy_reference' => $data['legacy_reference'],
                    'acquired_on' => $data['acquired_on'], 'reason' => $data['reason'],
                    'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
                    'response_payload' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => $now,
                ]);
                DB::table('maintenance_asset_change_events')->insert([
                    'asset_id' => $id, 'changed_by' => $actor->id,
                    'before_data' => '{}', 'after_data' => json_encode($response, JSON_THROW_ON_ERROR),
                    'reason' => $data['reason'], 'created_at' => $now,
                ]);

                return ['replayed' => false, 'data' => $response];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new AssetRegistrationConflict('Konflik identitas aset atau idempotensi. Muat ulang data dan gunakan key yang sama untuk retry.', 0, $exception);
        }
    }
}
