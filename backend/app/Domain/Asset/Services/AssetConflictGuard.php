<?php

declare(strict_types=1);

namespace App\Domain\Asset\Services;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use App\Domain\Maintenance\Queries\ResolveMaintenanceAssetDisposalState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceVehicleLoanState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Internal validation only, not authorization. Caller must hold the
 * coordination lock from the beginning of its outer write transaction.
 * Not activated until reciprocal workflow coverage is implemented.
 */
final class AssetConflictGuard
{
    public function assertOutboundAllowed(int $officeAssetId): void
    {
        $this->requireTransaction();
        $office = OfficeAsset::query()->lockForUpdate()->findOrFail($officeAssetId);
        $asset = MaintenanceAsset::query()->where('office_asset_id', $office->id)->lockForUpdate()->first();
        if ($asset !== null) {
            if ((int) $office->item_id !== (int) $asset->item_id || $office->asset_code !== $asset->asset_code) {
                throw new StockConflictException('Identitas aset Inventory tidak konsisten.');
            }
            $this->assertNoDisposal((int) $asset->id);
            $this->assertNoOpenActivity((int) $asset->id);
        }
    }

    public function assertNoOpenActivity(int $assetId): void
    {
        $this->requireTransaction();
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
        $at = CarbonImmutable::now('UTC');
        foreach ($asset->vehicleLoans()->lockForUpdate()->get() as $loan) {
            $state = app(ResolveMaintenanceVehicleLoanState::class)->resolve($loan, $at, true);
            if (! in_array($state['status'], ['requested', 'rejected', 'cancelled', 'returned'], true)) {
                throw new StockConflictException('Aset memiliki konflik peminjaman kendaraan.');
            }
        }
        foreach ($asset->workOrders()->lockForUpdate()->get() as $wo) {
            $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at, true);
            if (! in_array($state['status'], ['closed', 'cancelled'], true)) {
                throw new StockConflictException('Aset memiliki Work Order terbuka atau histori tidak valid.');
            }
        }
    }

    public function assertLoanInventoryAllowed(int $assetId): void
    {
        $this->assertNoDisposal($assetId);
        $office = $this->linkedOffice($assetId);
        if ($office === null) {
            return;
        }
        [$asset, $unit] = $office;
        if ($unit->status !== 'available' || ! in_array($unit->condition, ['good', 'fair'], true)
            || (int) $unit->company_id !== (int) $asset->company_id) {
            throw new StockConflictException('Status atau lokasi Inventory tidak mendukung peminjaman.');
        }
    }

    public function assertWorkOrderInventoryAllowed(int $assetId): void
    {
        $this->assertNoDisposal($assetId);
        $office = $this->linkedOffice($assetId);
        if ($office !== null && ! in_array($office[1]->status, ['available', 'damaged', 'in_use'], true)) {
            throw new StockConflictException('Status Inventory tidak mendukung Work Order.');
        }
    }

    public function assertNoDisposal(int $assetId): void
    {
        $this->requireTransaction();
        foreach (MaintenanceAssetDisposal::query()->where('asset_id', $assetId)->orderBy('id')->lockForUpdate()->get() as $row) {
            $status = app(ResolveMaintenanceAssetDisposalState::class)->resolve($row, true)['status'];
            if (! in_array($status, ['requested', 'rejected', 'cancelled'], true)) {
                throw new StockConflictException('Aset memiliki konflik disposal atau histori disposal tidak valid.');
            }
        }
    }

    private function linkedOffice(int $assetId): ?array
    {
        $this->requireTransaction();
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
        if ($asset->office_asset_id === null) {
            return null;
        }
        $unit = OfficeAsset::query()->lockForUpdate()->find($asset->office_asset_id);
        if ($unit === null || (int) $unit->item_id !== (int) $asset->item_id
            || $unit->asset_code !== $asset->asset_code) {
            throw new StockConflictException('Identitas aset Inventory tidak konsisten.');
        }
        return [$asset, $unit];
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Validasi konflik aset memerlukan transaksi aktif.');
        }
    }
}
