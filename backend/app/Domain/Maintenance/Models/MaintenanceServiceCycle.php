<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Pinned rules and baseline; only an irreversible evidence-linked close is mutable. */
final class MaintenanceServiceCycle extends Model
{
    protected $table = 'maintenance_service_cycles';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'open_slot' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $cycle): void {
            $allowed = ['open_slot', 'closing_service_id', 'closed_at'];
            if ((int) $cycle->getRawOriginal('open_slot') !== 1
                || array_diff(array_keys($cycle->getDirty()), $allowed) !== []
                || $cycle->open_slot !== null
                || $cycle->closing_service_id === null
                || $cycle->closed_at === null) {
                throw new LogicException('Siklus servis hanya dapat ditutup sekali dengan bukti servis.');
            }
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori siklus servis tidak dapat dihapus.');
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlanVersion::class, 'plan_version_id');
    }

    public function baseline(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceRecord::class, 'baseline_service_id');
    }

    public function closingService(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceRecord::class, 'closing_service_id');
    }
}
