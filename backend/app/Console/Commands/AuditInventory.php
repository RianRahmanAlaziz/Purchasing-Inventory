<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditInventory extends Command
{
    protected $signature = 'inventory:audit';

    protected $description = 'Periksa konsistensi saldo per PT dan identitas aset tanpa mengubah data';

    public function handle(): int
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->error('Audit ini memerlukan MySQL atau MariaDB yang mendukung CTE.');

            return self::FAILURE;
        }

        // Satu SELECT agar seluruh pemeriksaan memakai snapshot yang sama.
        // Kuantitas tetap DECIMAL di SQL, bukan float PHP.
        $issues = DB::select(<<<'SQL'
            WITH balance_totals AS (
                SELECT item_id, SUM(quantity) AS quantity
                FROM inventory_balances GROUP BY item_id
            ), available_rows AS (
                SELECT b.item_id, b.company_id, b.quantity AS ledger, 0 AS units
                FROM inventory_balances b JOIN items i ON i.id = b.item_id
                WHERE i.item_type = 'office_asset'
                UNION ALL
                SELECT item_id, company_id, 0, COUNT(*)
                FROM office_assets WHERE status = 'available'
                GROUP BY item_id, company_id
            ), transit_rows AS (
                SELECT l.item_id, t.from_company_id AS company_id,
                    l.quantity AS document_qty, 0 AS units
                FROM inventory_transfer_items l
                JOIN inventory_transfers t ON t.id = l.inventory_transfer_id
                JOIN items i ON i.id = l.item_id
                WHERE t.status = 'sent' AND i.item_type = 'office_asset'
                UNION ALL
                SELECT item_id, company_id, 0, COUNT(*)
                FROM office_assets WHERE status = 'in_transit'
                GROUP BY item_id, company_id
            )
            SELECT 'stock_projection_mismatch' AS issue, i.id AS item_id,
                NULL AS company_id, NULL AS asset_id,
                i.stock_quantity AS recorded, COALESCE(b.quantity, 0) AS expected
            FROM items i LEFT JOIN balance_totals b ON b.item_id = i.id
            WHERE i.stock_quantity <> COALESCE(b.quantity, 0)
            UNION ALL
            SELECT 'asset_available_mismatch', item_id, company_id, NULL,
                SUM(ledger), SUM(units)
            FROM available_rows GROUP BY item_id, company_id
            HAVING SUM(ledger) <> SUM(units)
            UNION ALL
            SELECT 'asset_transit_mismatch', item_id, company_id, NULL,
                SUM(document_qty), SUM(units)
            FROM transit_rows GROUP BY item_id, company_id
            HAVING SUM(document_qty) <> SUM(units)
            UNION ALL
            SELECT 'asset_invalid_state', a.item_id, a.company_id, a.id, NULL, NULL
            FROM office_assets a JOIN items i ON i.id = a.item_id
            JOIN companies c ON c.id = a.company_id
            WHERE i.item_type <> 'office_asset' OR c.deleted_at IS NOT NULL
                OR a.status NOT IN ('available', 'in_transit', 'in_use', 'damaged', 'disposed')
                OR a.`condition` NOT IN ('good', 'fair', 'damaged')
                OR (a.status = 'damaged' AND a.`condition` <> 'damaged')
                OR (a.status NOT IN ('damaged', 'disposed') AND a.`condition` = 'damaged')
                OR (a.status = 'in_use' AND TRIM(COALESCE(a.holder_name, '')) = '')
                OR (a.status <> 'in_use' AND a.holder_name IS NOT NULL)
            UNION ALL
            SELECT 'asset_disposal_missing_history', a.item_id, a.company_id, a.id, NULL, NULL
            FROM office_assets a
            WHERE a.status = 'disposed' AND NOT EXISTS (
                SELECT 1 FROM maintenance_asset_disposals d
                JOIN maintenance_assets m ON m.id = d.asset_id
                JOIN maintenance_asset_disposal_events e ON e.disposal_id = d.id AND e.event_type = 'complete'
                JOIN asset_events ae ON ae.office_asset_id = a.id AND ae.action = 'disposed'
                WHERE d.office_asset_id = a.id AND d.status = 'completed' AND m.is_active = 0
                    AND d.location_company_id = a.company_id AND m.office_asset_id = a.id
                    AND ae.operation_key = CONCAT('asset-disposal:', d.id)
                    AND ((ae.from_status = 'available' AND EXISTS (
                        SELECT 1 FROM stock_movements sm WHERE sm.asset_id = a.id
                            AND sm.movement_type = 'asset_disposal' AND sm.quantity_change = -1
                            AND sm.operation_key = CONCAT('asset-disposal:', d.id)
                    )) OR (ae.from_status = 'damaged' AND NOT EXISTS (
                        SELECT 1 FROM stock_movements sm WHERE sm.operation_key = CONCAT('asset-disposal:', d.id)
                    )))
            )
            UNION ALL
            SELECT 'asset_missing_history', a.item_id, a.company_id, a.id, NULL, NULL
            FROM office_assets a
            WHERE NOT EXISTS (SELECT 1 FROM asset_events e
                WHERE e.office_asset_id = a.id AND e.action = 'registered')
            UNION ALL
            SELECT 'balance_invalid_location', b.item_id, b.company_id, NULL,
                b.quantity, NULL
            FROM inventory_balances b LEFT JOIN companies c ON c.id = b.company_id
            WHERE b.quantity < 0 OR b.location_key <> COALESCE(b.company_id, 0)
                OR (b.quantity > 0 AND b.company_id IS NOT NULL AND c.deleted_at IS NOT NULL)
            ORDER BY issue, item_id, company_id, asset_id
            SQL);

        if ($issues !== []) {
            $this->table(
                ['Masalah', 'Item ID', 'PT ID', 'Asset ID', 'Tercatat', 'Seharusnya'],
                array_map(static fn ($issue): array => [
                    $issue->issue, $issue->item_id, $issue->company_id,
                    $issue->asset_id, $issue->recorded, $issue->expected,
                ], $issues),
            );
            $this->error('Audit gagal. Investigasi selisih sebelum melakukan koreksi.');

            return self::FAILURE;
        }

        $this->info('Audit lulus: tidak ditemukan selisih pada pemeriksaan yang dijalankan.');

        return self::SUCCESS;
    }
}
