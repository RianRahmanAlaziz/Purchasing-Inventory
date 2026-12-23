<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAtkCount;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RecordMaintenanceAtkCount
{
    public const WRITE = ['inventory.adjust', 'maintenance.atk.opname', 'maintenance.atk.opname-all-companies'];

    public const READ = ['inventory.view', 'maintenance.atk.view', 'maintenance.atk.view-all-companies'];

    public static function authorize(User $actor, array $permissions): void
    {
        abort_unless($actor->is_active
            && ($actor->roles()->where('guard_name', 'web')->exists() || $actor->employee()->where('is_active', true)->exists()), 403);
        foreach ($permissions as $permission) {
            abort_unless($actor->can($permission), 403);
        }
    }

    public function execute(int $itemId, int $companyId, string $expectedQuantity, string $countedQuantity,
        string $type, string $reason, string $key, User $actor): array
    {
        self::authorize($actor, self::WRITE);
        $expected = StockDecimal::parse($expectedQuantity);
        $counted = StockDecimal::parse($countedQuantity);
        $reason = trim($reason);
        $key = strtolower($key);
        if (! in_array($type, ['monthly', 'ad_hoc'], true) || mb_strlen($reason) < 5
            || mb_strlen($reason) > 1000 || ! Str::isUuid($key) || $companyId < 1 || $itemId < 1) {
            throw new StockConflictException('Input stock opname tidak valid.');
        }
        $actorId = (int) $actor->id;
        $hash = hash('sha256', json_encode(['atk-count:v1', $actorId, $itemId, $companyId,
            $expected, $counted, $type, $reason], JSON_THROW_ON_ERROR));
        // Separate key namespace: do not let a caller reuse an arbitrary
        // existing adjustment as evidence of a physical count.
        $adjustmentKey = (string) Str::uuid();
        $write = function (bool $replayOnly) use ($actorId, $itemId, $companyId, $expected, $counted, $type, $reason, $key, $hash, $adjustmentKey): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $fresh = User::query()->lockForUpdate()->find($actorId);
            abort_if($fresh === null, 403);
            self::authorize($fresh, self::WRITE);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, $companyId);
            $item = Item::query()->lockForUpdate()->findOrFail($itemId);
            $prior = MaintenanceAtkCount::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if (! hash_equals($prior->fingerprint, $hash)
                    || (int) $prior->item_id !== $itemId || (int) $prior->company_id !== $companyId
                    || (int) $prior->counted_by !== $actorId || $prior->count_type !== $type
                    || StockDecimal::parse($prior->expected_quantity) !== $expected
                    || StockDecimal::parse($prior->counted_quantity) !== $counted || $prior->reason !== $reason) {
                    throw new StockConflictException('Identitas stock opname sudah digunakan.');
                }
                $this->verify($prior, true);

                return ['row' => $prior, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            $category = Category::query()->sharedLock()->find($item->category_id);
            $company = Company::query()->sharedLock()->find($companyId);
            if ($category === null || ! $category->is_atk || ! $category->is_active || ! $item->is_active
                || $item->item_type !== 'consumable' || $item->awaiting_first_receipt || $company === null
                || trim((string) $item->unit) === '' || mb_strlen((string) $item->unit) > 100) {
                throw new StockConflictException('SKU ATK atau PT tidak memenuhi syarat opname.');
            }
            // A missing PT balance is zero, not the unallocated bucket.
            // Item lock serializes existing inventory writes. Do not initialize
            // balances when a physical count matches the system.
            $actual = StockDecimal::parse((string) (DB::table('inventory_balances')->where('item_id', $itemId)
                ->where('location_key', $companyId)->lockForUpdate()->value('quantity') ?? '0'));
            if ($actual !== $expected) {
                throw new StockConflictException('Saldo barang berubah. Hitung dan muat ulang stok sebelum opname.');
            }
            $adjustment = null;
            if ($counted !== $expected) {
                $adjustment = app(StockService::class)->adjustTo($itemId, StockDecimal::format($expected),
                    StockDecimal::format($counted), $reason, $actorId, $adjustmentKey, $companyId);
                if (! $adjustment->wasRecentlyCreated) {
                    throw new StockConflictException('Identitas adjustment internal sudah digunakan.');
                }
            }
            $row = new MaintenanceAtkCount;
            $row->forceFill([
                'item_id' => $itemId, 'company_id' => $companyId, 'counted_by' => $actorId,
                'count_type' => $type, 'unit_snapshot' => $item->unit,
                'expected_quantity' => StockDecimal::format($expected), 'counted_quantity' => StockDecimal::format($counted),
                'stock_adjustment_id' => $adjustment?->id, 'reason' => $reason,
                'created_at' => CarbonImmutable::now('UTC')->startOfSecond(), 'idempotency_key' => $key, 'fingerprint' => $hash,
            ])->save();
            $row->refresh();
            $this->verify($row, true);

            return ['row' => $row, 'replayed' => false];
        };
        try {
            return DB::transaction(fn () => $write(false), attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $result = DB::transaction(fn () => $write(true), attempts: 3);
            if ($result !== null) {
                return $result;
            }
            throw $exception;
        }
    }

    public function verify(MaintenanceAtkCount $row, bool $lock = false): void
    {
        $expected = StockDecimal::parse($row->expected_quantity);
        $counted = StockDecimal::parse($row->counted_quantity);
        $delta = StockDecimal::format($counted - $expected);
        if ($expected === $counted) {
            if ($row->stock_adjustment_id !== null) {
                throw new StockConflictException('Histori stock opname tidak konsisten.');
            }
            $row->setRelation('adjustment', null);

            return;
        }
        $query = $row->adjustment();
        if ($lock) {
            $query->lockForUpdate();
        }
        $adjustment = $query->first();
        $movementQuery = $adjustment?->movement();
        if ($lock && $movementQuery !== null) {
            $movementQuery->lockForUpdate();
        }
        $movement = $movementQuery?->first();
        if ($adjustment === null || $movement === null
            || (int) $adjustment->item_id !== (int) $row->item_id || (int) $adjustment->company_id !== (int) $row->company_id
            || (int) $adjustment->adjusted_by !== (int) $row->counted_by || $adjustment->reason !== $row->reason
            || $adjustment->stock_before !== $row->expected_quantity || $adjustment->stock_after !== $row->counted_quantity
            || $adjustment->quantity_difference !== $delta || $movement->movement_type !== 'adjustment'
            || (int) $movement->item_id !== (int) $row->item_id || (int) $movement->company_id !== (int) $row->company_id
            || (int) $movement->created_by !== (int) $row->counted_by || $movement->reason !== $row->reason
            || $movement->balance_before !== $row->expected_quantity || $movement->balance_after !== $row->counted_quantity
            || $movement->quantity_change !== $delta) {
            throw new StockConflictException('Histori adjustment stock opname tidak konsisten.');
        }
        $adjustment->setRelation('movement', $movement);
        $row->setRelation('adjustment', $adjustment);
    }

    public function receipt(MaintenanceAtkCount $row): array
    {
        return [
            'id' => (int) $row->id, 'item_id' => (int) $row->item_id, 'company_id' => (int) $row->company_id,
            'counted_by' => (int) $row->counted_by, 'count_type' => $row->count_type, 'unit' => $row->unit_snapshot,
            'expected_quantity' => $row->expected_quantity, 'counted_quantity' => $row->counted_quantity,
            'quantity_difference' => StockDecimal::format(StockDecimal::parse($row->counted_quantity) - StockDecimal::parse($row->expected_quantity)),
            'result' => $row->stock_adjustment_id === null ? 'matched' : 'adjusted',
            'stock_adjustment_id' => $row->stock_adjustment_id === null ? null : (int) $row->stock_adjustment_id,
            'movement_id' => $row->adjustment === null ? null : (int) $row->adjustment->movement->id,
            'reason' => $row->reason, 'created_at' => $row->created_at->toISOString(),
        ];
    }
}
