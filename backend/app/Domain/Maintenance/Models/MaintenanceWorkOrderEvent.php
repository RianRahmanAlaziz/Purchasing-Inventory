<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceWorkOrderEvent extends Model
{
    protected $table = 'maintenance_work_order_events';
    protected $guarded = ['*'];
    protected $hidden = ['reason', 'actual_work', 'work_result', 'idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['sequence_no' => 'integer', 'created_at' => 'datetime', 'planned_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori event Work Order tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori event Work Order tidak dapat dihapus.');
        });
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(MaintenanceWorkOrder::class, 'work_order_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }
}
