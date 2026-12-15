<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Category\Models\Category;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use Illuminate\Support\Str;

trait MaintenancePartSchemaFixtures
{
    private function sku(): Item
    {
        $category = Category::query()->create([
            'code' => 'P'.Str::upper(Str::random(8)), 'name' => 'Synthetic spare part '.Str::random(8), 'is_active' => true,
        ]);
        return Item::query()->create([
            'category_id' => $category->id, 'sku' => 'PART-'.Str::upper(Str::random(16)),
            'name' => 'Synthetic consumable', 'unit' => 'pcs', 'item_type' => 'consumable',
            'minimum_stock' => '1.000', 'is_active' => true,
        ]);
    }

    private function partRow(MaintenanceWorkOrder $wo, Item $item, array $changes = []): array
    {
        return array_replace([
            'work_order_id' => $wo->id, 'item_id' => $item->id, 'qty_requested' => '5.250',
            'unit_snapshot' => $item->unit, 'authorized_by' => $wo->created_by, 'reason' => 'Synthetic authorization',
            'created_at' => now(), 'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes);
    }

    private function part(MaintenanceWorkOrder $wo, Item $item, array $changes = []): MaintenanceWorkOrderPart
    {
        $row = new MaintenanceWorkOrderPart();
        $row->forceFill($this->partRow($wo, $item, $changes))->save();
        return $row->refresh();
    }

    private function transactionRow(MaintenanceWorkOrderPart $part, array $changes = []): array
    {
        return array_replace([
            'work_order_part_id' => $part->id, 'transaction_type' => 'issue', 'original_issue_id' => null,
            'quantity' => '1.125', 'created_by' => $part->authorized_by, 'reason' => 'Synthetic handover',
            'created_at' => now(), 'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes);
    }

    private function transactionRecord(MaintenanceWorkOrderPart $part, array $changes = []): MaintenancePartIssue
    {
        $row = new MaintenancePartIssue();
        $row->forceFill($this->transactionRow($part, $changes))->save();
        return $row->refresh();
    }

    private function movementRow(MaintenanceWorkOrderPart $part, ?MaintenancePartIssue $transaction = null, array $changes = []): array
    {
        // Raw synthetic row for FK tests only; never used to mutate stock.
        return array_replace([
            'item_id' => $part->item_id, 'company_id' => $part->workOrder->company_id,
            'created_by' => $part->authorized_by, 'movement_type' => 'maintenance_out',
            'quantity_change' => '-1.125', 'balance_before' => '5.000', 'balance_after' => '3.875',
            'reason' => 'Synthetic schema test', 'created_at' => now(), 'maintenance_part_issue_id' => $transaction?->id,
        ], $changes);
    }
}
