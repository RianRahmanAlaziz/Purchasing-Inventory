<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Inventory\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

final class MaintenancePartIssue extends Model
{
    protected $table = 'maintenance_part_issues';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori spare part tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori spare part tidak dapat dihapus.');
        });
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(MaintenanceWorkOrderPart::class, 'work_order_part_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function originalIssue(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_issue_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(self::class, 'original_issue_id')->orderBy('id');
    }

    public function movement(): HasOne
    {
        return $this->hasOne(StockMovement::class, 'maintenance_part_issue_id');
    }
}
