<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Item\Models\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceWorkOrderPart extends Model
{
    protected $table = 'maintenance_work_order_parts';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty_requested' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Kebutuhan spare part tidak dapat diubah langsung.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Kebutuhan spare part tidak dapat dihapus.');
        });
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(MaintenanceWorkOrder::class, 'work_order_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MaintenancePartIssue::class, 'work_order_part_id')->orderBy('id');
    }
}
