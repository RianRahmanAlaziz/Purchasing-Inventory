<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Inventory\Models\StockAdjustment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceAtkCount extends Model
{
    protected $table = 'maintenance_atk_counts';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['expected_quantity' => 'decimal:3', 'counted_quantity' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori stock opname tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori stock opname tidak dapat dihapus.');
        });
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }
}
