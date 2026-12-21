<?php

declare(strict_types=1);

namespace App\Domain\Item\Models;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Category\Models\Category;
use App\Domain\Inventory\Models\InventoryBalance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Item extends Model
{
    // Saldo stok dan harga pembelian terakhir diperbarui oleh layanan mutasi stok.
    protected $fillable = [
        'category_id',
        'item_type',
        'sku',
        'name',
        'specification',
        'unit',
        'minimum_stock',
        'maximum_stock',
        'reference_price',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'stock_quantity' => 'decimal:3',
            'minimum_stock' => 'decimal:3',
            'maximum_stock' => 'decimal:3',
            'reference_price' => 'decimal:2',
            'last_purchase_price' => 'decimal:2',
            'is_active' => 'boolean',
            'is_low_stock' => 'boolean',
            'awaiting_first_receipt' => 'boolean',
            'unit_locked' => 'boolean',
            'is_asset_trackable' => 'boolean',
        ];
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(OfficeAsset::class);
    }

    public function assetHolders(): HasMany
    {
        return $this->assets()
            ->select('item_id', 'company_id', 'holder_name')
            ->selectRaw('COUNT(*) as quantity')
            ->where('status', 'in_use')
            ->whereNotNull('holder_name')
            ->groupBy('item_id', 'company_id', 'holder_name')
            ->orderBy('company_id')
            ->orderBy('holder_name')
            ->with('company:id,name');
    }

    public static function stockExpression(?int $companyId = null): string
    {
        return $companyId === null
            ? 'items.stock_quantity'
            : '(SELECT COALESCE(SUM(quantity), 0) FROM inventory_balances WHERE item_id = items.id AND company_id = ' . (int) $companyId . ')';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    // Current master classification, not a historical category snapshot.
    // Operational active/received/location filters remain independent.
    public function scopeAtk(Builder $query): Builder
    {
        return $query->where('items.item_type', 'consumable')
            ->whereHas('category', static fn (Builder $category) => $category->where('categories.is_atk', true));
    }

    public function scopeInInventory(Builder $query): Builder
    {
        return $query->where('items.awaiting_first_receipt', false);
    }

    // MySQL DECIMAL dibandingkan di SQL, tidak dengan float PHP.
    public function scopeWithStockAlert(
        Builder $query,
        ?int $companyId = null
    ): Builder {
        $stock = self::stockExpression($companyId);

        return $query
            ->select('items.*')
            ->selectRaw(self::unitLockExpression() . ' AS unit_locked')
            ->selectRaw($stock . ' AS company_stock_quantity')
            ->selectRaw(
                'CASE WHEN ' . $stock . ' <= items.minimum_stock THEN 1 ELSE 0 END AS is_low_stock'
            )
            ->selectRaw(
                "CASE WHEN {$stock} <= items.minimum_stock THEN 'low_stock'
                WHEN {$stock} > items.maximum_stock THEN 'overstock'
                ELSE 'normal_stock' END AS stock_level"
            );
    }

    public static function unitLockExpression(): string
    {
        return '(items.stock_quantity <> 0'
            . ' OR EXISTS (SELECT 1 FROM inventory_balances WHERE inventory_balances.item_id = items.id AND quantity <> 0)'
            . ' OR EXISTS (SELECT 1 FROM stock_movements WHERE stock_movements.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM purchase_order_items WHERE purchase_order_items.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM distribution_items WHERE distribution_items.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM inventory_transfer_items WHERE inventory_transfer_items.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM office_assets WHERE office_assets.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM maintenance_assets WHERE maintenance_assets.item_id = items.id)'
            . ' OR EXISTS (SELECT 1 FROM maintenance_work_order_parts WHERE maintenance_work_order_parts.item_id = items.id))';
    }

    public function unitIsLocked(): bool
    {
        if (array_key_exists('unit_locked', $this->attributes)) {
            return (bool) $this->unit_locked;
        }

        return (bool) self::query()
            ->whereKey($this->id)
            ->selectRaw(self::unitLockExpression() . ' AS unit_locked')
            ->firstOrFail()
            ->unit_locked;
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn(
            'items.stock_quantity',
            '<=',
            'items.minimum_stock'
        );
    }
}
