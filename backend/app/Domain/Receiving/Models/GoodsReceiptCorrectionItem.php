<?php

declare(strict_types=1);

namespace App\Domain\Receiving\Models;

use App\Domain\Inventory\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class GoodsReceiptCorrectionItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['qty_received_before' => 'decimal:3', 'qty_damaged_before' => 'decimal:3',
            'qty_received_after' => 'decimal:3', 'qty_damaged_after' => 'decimal:3', 'quantity_change' => 'decimal:3'];
    }

    public function receiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }

    public function movement(): HasOne
    {
        return $this->hasOne(StockMovement::class, 'goods_receipt_correction_item_id');
    }
}
