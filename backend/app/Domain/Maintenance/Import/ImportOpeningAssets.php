<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Import;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Maintenance\Actions\RegisterOpeningAsset;
use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Domain\Maintenance\Queries\ListOpeningAssetCandidates;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ImportOpeningAssets
{
    public function authorize(User $actor): void
    {
        app(RegisterOpeningAsset::class)->authorize($actor);
        abort_unless($actor->can('maintenance.assets.import-existing'), 403);
    }

    public function preview(UploadedFile $file, User $actor): array
    {
        $this->authorize($actor);
        $rows = app(ReadOpeningAssetWorkbook::class)->read($file->getPathname());
        $hash = hash_file('sha256', $file->getPathname());

        return $this->prepare($rows, $actor) + ['file_sha256' => $hash];
    }

    public function execute(UploadedFile $file, string $hash, string $key, User $actor): array
    {
        $this->authorize($actor);
        $actual = hash_file('sha256', $file->getPathname());
        if ($actual === false || ! hash_equals($actual, strtolower($hash))) {
            throw ValidationException::withMessages(['file' => ['File berubah. Lakukan preview ulang.']]);
        }
        $rows = app(ReadOpeningAssetWorkbook::class)->read($file->getPathname());
        $key = strtolower($key);

        return DB::transaction(function () use ($rows, $actual, $key, $actor): array {
            app(AssetTransactionCoordinator::class)->acquire();
            $actor = User::query()->findOrFail($actor->id);
            $this->authorize($actor);
            $scope = app(ResolveMaintenanceCompanyScope::class);
            $prior = DB::table('maintenance_opening_imports')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if ((int) $prior->imported_by !== (int) $actor->id || ! hash_equals($prior->file_sha256, $actual)) {
                    throw new AssetRegistrationConflict('Idempotency key telah digunakan untuk import berbeda.');
                }
                $result = json_decode($prior->response_payload, true, 512, JSON_THROW_ON_ERROR);
                foreach ($result['assets'] as $asset) {
                    $scope->requireCompany($actor, (int) $asset['company_id']);
                    if ($asset['office_asset_id'] !== null) {
                        $location = DB::table('office_assets')->where('id', $asset['office_asset_id'])->value('company_id');
                        abort_if($location === null, 409);
                        $scope->requireCompany($actor, (int) $location);
                    }
                }

                return $result + ['replayed' => true];
            }
            $preview = $this->prepare($rows, $actor);
            if ($preview['invalid_count'] > 0) {
                throw ValidationException::withMessages(['file' => ['Terdapat baris tidak valid. Tidak ada aset yang disimpan; lakukan preview ulang.']]);
            }
            $assets = [];
            foreach ($preview['rows'] as $row) {
                try {
                    $result = app(RegisterOpeningAsset::class)->execute(
                        $row['payload'] + ['idempotency_key' => (string) Str::uuid()], $actor
                    );
                } catch (AssetRegistrationConflict $exception) {
                    throw new AssetRegistrationConflict('Baris '.$row['row'].': '.$exception->getMessage(), 0, $exception);
                }
                $assets[] = $result['data'] + ['row' => $row['row']];
            }
            $response = ['created_count' => count($assets), 'assets' => $assets, 'file_sha256' => $actual];
            DB::table('maintenance_opening_imports')->insert([
                'imported_by' => $actor->id, 'idempotency_key' => $key, 'file_sha256' => $actual,
                'row_count' => count($assets), 'response_payload' => json_encode($response, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $response + ['replayed' => false];
        }, attempts: 3);
    }

    private function prepare(array $rows, User $actor): array
    {
        $companies = app(OpeningAssetWorkbook::class)->companies($actor);
        $allowed = array_keys($companies);
        $labels = array_flip($companies);
        $types = array_flip(array_map('mb_strtolower', OpeningAssetWorkbook::TYPES));
        $seen = [];
        $results = [];
        $valid = 0;
        foreach ($rows as $number => $row) {
            $method = mb_strtolower($row['method']);
            $company = $labels[$row['company']] ?? (
                ctype_digit($row['company']) && isset($companies[(int) $row['company']]) ? (int) $row['company'] : null
            );
            $type = $types[mb_strtolower($row['asset_type'])] ?? strtolower($row['asset_type']);
            $nullable = static fn (string $value): ?string => $value === '' ? null : $value;
            $candidate = null;
            $errors = [];
            if ($company === null) {
                $errors['company'] = ['Pilih PT yang masih berada dalam cakupan akses.'];
            }
            if ($method === 'inventory' && $company !== null && $row['office_asset_code'] !== '') {
                $candidate = app(ListOpeningAssetCandidates::class)->query($allowed)
                    ->where('sa.company_id', $company)->where('oa.asset_code', $row['office_asset_code'])->first();
                if ($candidate === null) {
                    $errors['office_asset_code'] = ['Kode bukan kandidat Inventory existing yang tersedia pada PT ini.'];
                }
            }

            $payload = [
                'method' => $method, 'company_id' => $company,
                'legacy_reference' => $nullable(mb_strtoupper($row['legacy_reference'])),
                'office_asset_id' => $candidate?->office_asset_id,
                'asset_name' => $row['asset_name'], 'asset_type' => $type,
                'serial_number' => $nullable($row['serial_number']),
                'location' => $nullable($row['location']), 'notes' => $nullable($row['notes']),
                'acquired_on' => $nullable($row['acquired_on']), 'reason' => $row['reason'],
            ];
            // Mirror the single-registration contract before invoking its action.
            $rules = [
                'method' => ['required', Rule::in(['manual', 'inventory'])],
                'company_id' => ['required', 'integer', 'min:1'],
                'legacy_reference' => ['required_if:method,manual', 'prohibited_unless:method,manual', 'nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/'],
                'office_asset_id' => ['required_if:method,inventory', 'prohibited_unless:method,inventory', 'nullable', 'integer', 'min:1'],
                'asset_name' => ['required', 'string', 'min:2', 'max:200'],
                'asset_type' => ['required', Rule::in(array_keys(OpeningAssetWorkbook::TYPES))],
                'serial_number' => ['prohibited_unless:method,manual', 'nullable', 'string', 'max:120'],
                'location' => ['nullable', 'string', 'max:200'],
                'notes' => ['nullable', 'string', 'max:5000'],
                'acquired_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ];
            $validator = Validator::make($payload, $rules);
            if ($validator->fails()) {
                $errors += $validator->errors()->toArray();
            }
            if ($method === 'manual' && $row['office_asset_code'] !== '') {
                $errors['office_asset_code'] = ['Metode Manual tidak boleh menggunakan kode Inventory.'];
            }
            if ($method === 'inventory' && $row['office_asset_code'] === '') {
                $errors['office_asset_code'] = ['Kode aset Inventory wajib diisi.'];
            }

            if ($errors === []) {
                $ref = $payload['legacy_reference'];
                $serial = $candidate?->serial_number ?? $payload['serial_number'];
                if ($ref !== null && (
                    DB::table('maintenance_opening_registrations')->where('company_id', $company)->where('legacy_reference', $ref)->exists()
                    || DB::table('maintenance_assets')->where('asset_code', $ref)->exists()
                    || DB::table('office_assets')->where('asset_code', $ref)->exists()
                )) {
                    $errors['legacy_reference'] = ['Referensi aset telah tercatat.'];
                }
                if ($serial !== null && trim($serial) !== '') {
                    $identity = mb_strtolower(trim($serial));
                    if (DB::table('maintenance_assets')->whereRaw('LOWER(TRIM(serial_number)) = ?', [$identity])->exists()
                        || ($candidate === null && DB::table('office_assets')->whereRaw('LOWER(TRIM(serial_number)) = ?', [$identity])->exists())) {
                        $errors['serial_number'] = ['Nomor seri telah tercatat.'];
                    }
                }
                $keys = array_filter([
                    $ref !== null ? 'ref:'.$company.':'.$ref : null,
                    $candidate !== null ? 'office:'.$candidate->office_asset_id : null,
                    $serial !== null && trim($serial) !== '' ? 'serial:'.mb_strtolower(trim($serial)) : null,
                ]);
                foreach ($keys as $identity) {
                    if (isset($seen[$identity])) {
                        $errors['duplicate'] = ['Identitas berulang dengan baris '.$seen[$identity].'.'];
                    }
                    $seen[$identity] ??= $number;
                }
            }

            if ($errors === []) {
                $valid++;
            }
            $results[] = [
                'row' => $number, 'valid' => $errors === [], 'errors' => $errors,
                'source' => $row, 'payload' => $errors === [] ? $payload : null,
            ];
        }

        return ['total_count' => count($results), 'valid_count' => $valid,
            'invalid_count' => count($results) - $valid, 'rows' => $results];
    }
}
