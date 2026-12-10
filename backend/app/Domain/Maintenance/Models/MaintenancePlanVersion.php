<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable effective-dated rules; not a service cycle or a verified baseline. */
final class MaintenancePlanVersion extends Model
{
    protected $table = 'maintenance_plan_versions';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'interval_km' => 'decimal:3',
            'interval_months' => 'integer',
            'interval_hours' => 'decimal:3',
            'warning_km' => 'decimal:3',
            'warning_days' => 'integer',
            'warning_hours' => 'decimal:3',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Versi maintenance plan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Versi maintenance plan tidak dapat dihapus.');
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function cycles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MaintenanceServiceCycle::class, 'plan_version_id');
    }
}
