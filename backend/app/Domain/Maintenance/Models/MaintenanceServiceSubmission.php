<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Candidate evidence only. A submission is not a verified service record. */
final class MaintenanceServiceSubmission extends Model
{
    protected $table = 'maintenance_service_submissions';

    protected $guarded = ['*'];

    protected $hidden = ['idempotency_key', 'fingerprint'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'odometer_km' => 'decimal:3',
            'hourmeter_hours' => 'decimal:3',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Pengajuan bukti servis tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Pengajuan bukti servis tidak dapat dihapus.');
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function expectedVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlanVersion::class, 'expected_version_id');
    }

    public function expectedCycle(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceCycle::class, 'expected_cycle_id');
    }

    public function decision(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MaintenanceServiceDecision::class, 'submission_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function odometerReading(): BelongsTo
    {
        return $this->belongsTo(MaintenanceMeterReading::class, 'odometer_reading_id');
    }

    public function hourmeterReading(): BelongsTo
    {
        return $this->belongsTo(MaintenanceMeterReading::class, 'hourmeter_reading_id');
    }
}
