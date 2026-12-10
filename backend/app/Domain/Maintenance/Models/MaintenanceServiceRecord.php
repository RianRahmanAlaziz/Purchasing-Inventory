<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable verified evidence. No automatic inference from operational readings. */
final class MaintenanceServiceRecord extends Model
{
    protected $table = 'maintenance_service_records';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'odometer_km' => 'decimal:3',
            'hourmeter_hours' => 'decimal:3',
            'verified_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori servis tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori servis tidak dapat dihapus.');
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function odometerReading(): BelongsTo
    {
        return $this->belongsTo(MaintenanceMeterReading::class, 'odometer_reading_id');
    }

    public function hourmeterReading(): BelongsTo
    {
        return $this->belongsTo(MaintenanceMeterReading::class, 'hourmeter_reading_id');
    }

    public function decision(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MaintenanceServiceDecision::class, 'service_record_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
