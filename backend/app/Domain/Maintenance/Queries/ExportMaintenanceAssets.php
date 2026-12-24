<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Import\OpeningAssetWorkbook;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ExportMaintenanceAssets
{
    public function create(array $filters, User $actor): string
    {
        Gate::forUser($actor)->authorize('viewAny', MaintenanceAsset::class);
        abort_unless($actor->is_active && $actor->can('maintenance.assets.export'), 403);
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $locationScope = $scope->requireIds($actor);
        $allowed = $scope->requireIds($actor, isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        if (isset($filters['location_company_id'])) {
            $scope->requireCompany($actor, (int) $filters['location_company_id']);
        }
        if (filter_var($filters['without_vehicle_profile'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            Gate::forUser($actor)->authorize('viewAny', MaintenanceVehicleProfile::class);
        }

        $rows = [[
            'Kode Aset', 'Nama Aset', 'Jenis Aset', 'PT Pemilik', 'PT Lokasi Inventory', 'Kode Barang',
            'Nomor Seri', 'Lokasi Deskripsi', 'Status Aset', 'Status Inventory', 'Sumber Registrasi',
            'Metode Opening', 'Referensi Aset Lama', 'Tanggal Perolehan', 'Tanggal Registrasi (WIB)', 'Catatan', 'Petugas Registrasi',
        ]];
        $query = DB::table('maintenance_assets as ma')
            ->join('companies as owner', 'owner.id', '=', 'ma.company_id')
            ->leftJoin('office_assets as oa', 'oa.id', '=', 'ma.office_asset_id')
            ->leftJoin('companies as location', 'location.id', '=', 'oa.company_id')
            ->leftJoin('items as i', 'i.id', '=', 'ma.item_id')
            ->leftJoin('users as registrar', 'registrar.id', '=', 'ma.registered_by')
            ->leftJoin('maintenance_opening_registrations as opening', 'opening.asset_id', '=', 'ma.id')
            ->whereIn('ma.company_id', $allowed);
        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $search = trim($filters['search']);
            $query->where(fn ($q) => $q->where('ma.asset_code', 'like', '%'.$search.'%')
                ->orWhere('ma.asset_name', 'like', '%'.$search.'%')->orWhere('ma.serial_number', 'like', '%'.$search.'%'));
        }
        if (isset($filters['asset_type'])) {
            $query->where('ma.asset_type', $filters['asset_type']);
        }
        if (isset($filters['location_company_id'])) {
            $query->where('oa.company_id', $filters['location_company_id']);
        }
        if (array_key_exists('is_active', $filters)) {
            $query->where('ma.is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (filter_var($filters['without_vehicle_profile'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('maintenance_vehicle_profiles as vp')->whereColumn('vp.asset_id', 'ma.id'));
        }
        $query->select([
            'ma.id', 'ma.asset_code', 'ma.asset_name', 'ma.asset_type', 'owner.name as owner_name',
            'location.name as location_name', 'oa.company_id as location_id', 'i.sku', 'ma.serial_number',
            'ma.location as physical_location', 'ma.is_active', 'oa.status as inventory_status',
            'ma.registration_source', 'opening.method', 'opening.legacy_reference', 'opening.acquired_on', 'ma.registered_at', 'ma.notes', 'registrar.name as registrar_name',
        ]);

        $bytes = 0;
        foreach ($query->lazyById(250, 'ma.id', 'id') as $asset) {
            if (count($rows) > 5000) {
                throw ValidationException::withMessages(['export' => ['Maksimal 5.000 aset per ekspor. Gunakan filter PT atau jenis aset.']]);
            }
            $locationVisible = $asset->location_id === null || in_array((int) $asset->location_id, $locationScope, true);
            $row = [
                $asset->asset_code, $asset->asset_name, OpeningAssetWorkbook::TYPES[$asset->asset_type] ?? $asset->asset_type,
                $asset->owner_name, $locationVisible ? $asset->location_name : null, $asset->sku, $asset->serial_number,
                $asset->physical_location, $asset->is_active ? 'Aktif' : 'Nonaktif',
                $locationVisible ? $asset->inventory_status : null, $asset->registration_source,
                $asset->method, $asset->legacy_reference, $asset->acquired_on,
                $asset->registered_at === null ? null : \Carbon\CarbonImmutable::parse($asset->registered_at, config('app.timezone'))->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                $asset->notes, $asset->registrar_name,
            ];
            $bytes += array_sum(array_map(fn ($value): int => strlen((string) ($value ?? '')), $row));
            if ($bytes > 8 * 1024 * 1024) {
                throw ValidationException::withMessages(['export' => ['Isi ekspor terlalu besar. Gunakan filter PT atau jenis aset.']]);
            }
            $rows[] = $row;
        }

        return app(OpeningAssetWorkbook::class)->write(['Master Aset' => $rows]);
    }
}
