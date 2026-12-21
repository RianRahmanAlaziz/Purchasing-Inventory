<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use Carbon\CarbonImmutable;

final class ResolveMaintenancePartHistory
{
    // Caller owns the consistent read snapshot or the parent/part/item locks.
    public function resolve(MaintenanceWorkOrderPart $part, MaintenanceWorkOrder $wo, CarbonImmutable $at, bool $lock = false): array
    {
        $limit = StockDecimal::parse((string) $part->qty_requested);
        if ((int) $part->work_order_id !== (int) $wo->id || $limit <= 0
            || $part->created_at->lessThan($wo->created_at) || $part->created_at->greaterThan($at)
            || trim($part->unit_snapshot) === '' || trim($part->reason) === '') {
            throw new StockConflictException('Histori kebutuhan spare part tidak konsisten.');
        }
        $issued = 0;
        $returned = 0;
        $net = 0;
        $availableByIssue = [];
        $issueTimes = [];
        $lastAt = $part->created_at;
        $query = $part->transactions();
        if ($lock) {
            $query->lockForUpdate();
        }
        $transactions = $query->get();
        foreach ($transactions as $previous) {
            $qty = StockDecimal::parse((string) $previous->quantity);
            if ($qty <= 0 || $previous->created_at->lessThan($lastAt)
                || $previous->created_at->greaterThan($at) || trim($previous->reason) === '') {
                throw new StockConflictException('Histori spare part tidak konsisten.');
            }
            $lastAt = $previous->created_at;
            if ($previous->transaction_type === 'issue' && $previous->original_issue_id === null) {
                $issued = StockDecimal::add($issued, $qty);
                $net = StockDecimal::add($net, $qty);
                $availableByIssue[(int) $previous->id] = $qty;
                $issueTimes[(int) $previous->id] = $previous->created_at;
            } elseif ($previous->transaction_type === 'return' && $previous->original_issue_id !== null) {
                $originalId = (int) $previous->original_issue_id;
                if (! array_key_exists($originalId, $availableByIssue)
                    || $qty > $availableByIssue[$originalId]
                    || $previous->created_at->lessThan($issueTimes[$originalId])) {
                    throw new StockConflictException('Histori retur melebihi atau tidak cocok dengan pengeluaran asal.');
                }
                $availableByIssue[$originalId] -= $qty;
                $returned = StockDecimal::add($returned, $qty);
                $net = StockDecimal::add($net, -$qty);
            } else {
                throw new StockConflictException('Jenis transaksi spare part tidak konsisten.');
            }
            if ($net > $limit) {
                throw new StockConflictException('Histori pengeluaran bersih melebihi kebutuhan spare part.');
            }
            $previous->setRelation('movement', $this->movement($previous, $part, $wo, $qty, $lock));
        }
        if ($transactions->isNotEmpty() && ! in_array($wo->status, ['in_progress', 'completed', 'closed'], true)) {
            throw new StockConflictException('Status Work Order dan histori spare part tidak konsisten.');
        }

        return ['limit' => $limit, 'issued' => $issued, 'returned' => $returned, 'net' => $net,
            'available_by_issue' => $availableByIssue, 'transactions' => $transactions];
    }

    public function movement(
        MaintenancePartIssue $issue,
        MaintenanceWorkOrderPart $part,
        MaintenanceWorkOrder $wo,
        int $qty,
        bool $lock = false,
    ): StockMovement {
        $query = $issue->movement();
        if ($lock) {
            $query->lockForUpdate();
        }
        $movement = $query->first();
        $isReturn = $issue->transaction_type === 'return';
        $delta = $isReturn ? $qty : -$qty;
        if ($movement === null || $movement->movement_type !== ($isReturn ? 'maintenance_return' : 'maintenance_out')
            || (int) $movement->item_id !== (int) $part->item_id
            || (int) $movement->company_id !== (int) $wo->company_id
            || (int) $movement->created_by !== (int) $issue->created_by
            || $movement->reason !== $issue->reason
            || StockDecimal::parse((string) $movement->quantity_change, true) !== $delta
            || StockDecimal::parse((string) $movement->balance_before) + $delta !== StockDecimal::parse((string) $movement->balance_after)
            || $movement->goods_receipt_item_id !== null || $movement->distribution_item_id !== null
            || $movement->stock_adjustment_id !== null || $movement->goods_receipt_correction_item_id !== null
            || $movement->transfer_item_id !== null || $movement->asset_id !== null
            || $movement->from_company_id !== null || $movement->to_company_id !== null
            || $movement->operation_key !== null) {
            throw new StockConflictException('Mutasi stok spare part tidak konsisten.');
        }

        return $movement;
    }
}
