<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ListOpeningAssetCandidates
{
    public function query(array $allowedCompanies): Builder
    {
        return DB::table('office_assets as oa')
            ->join('stock_adjustments as sa', 'sa.id', '=', 'oa.source_id')
            ->join('items as i', 'i.id', '=', 'oa.item_id')
            ->join('companies as owner', 'owner.id', '=', 'sa.company_id')
            ->join('companies as location', 'location.id', '=', 'oa.company_id')
            ->where('oa.source_type', 'stock_adjustment')
            ->whereColumn('sa.item_id', 'oa.item_id')
            ->where('oa.source_unit', '>', 0)
            ->whereColumn('oa.source_unit', '<=', 'sa.quantity_difference')
            ->whereIn('oa.status', ['available', 'in_use', 'damaged'])
            ->where('i.is_active', true)
            ->where('i.item_type', 'office_asset')
            ->where('i.is_asset_trackable', true)
            ->whereNull('owner.deleted_at')
            ->whereNull('location.deleted_at')
            ->whereIn('sa.company_id', $allowedCompanies)
            ->whereIn('oa.company_id', $allowedCompanies)
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('asset_events as ae')
                    ->whereColumn('ae.office_asset_id', 'oa.id')
                    ->whereColumn('ae.to_company_id', 'sa.company_id')
                    ->where('ae.action', 'registered');
            })
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('stock_movements as sm')
                    ->whereColumn('sm.stock_adjustment_id', 'sa.id')
                    ->whereColumn('sm.item_id', 'oa.item_id')
                    ->whereColumn('sm.company_id', 'sa.company_id')
                    ->where('sm.movement_type', 'adjustment');
            })
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('maintenance_assets as ma')
                    ->whereColumn('ma.office_asset_id', 'oa.id');
            })
            ->select([
                'oa.id as office_asset_id', 'oa.asset_code', 'oa.serial_number',
                'oa.item_id', 'i.name as item_name', 'i.sku',
                'sa.company_id as company_id', 'owner.name as company_name',
                'oa.company_id as location_company_id', 'location.name as location_company_name',
                'oa.status as inventory_status',
            ]);
    }
}
