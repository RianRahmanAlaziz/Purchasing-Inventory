<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Stable task identity; publication and lifecycle belong to dedicated Actions. */
final class MaintenancePlan extends Model
{
    protected $table = 'maintenance_plans';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Identitas maintenance plan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Maintenance plan tidak dapat dihapus.');
        });
    }

    public function vehicleProfile(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehicleProfile::class, 'vehicle_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MaintenancePlanVersion::class, 'plan_id')->orderByDesc('effective_from');
    }

    public function serviceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceServiceRecord::class, 'plan_id')->orderByDesc('service_date')->orderByDesc('id');
    }

    public function serviceCycles(): HasMany
    {
        return $this->hasMany(MaintenanceServiceCycle::class, 'plan_id')->orderByDesc('opened_at')->orderByDesc('id');
    }

    public function serviceSubmissions(): HasMany
    {
        return $this->hasMany(MaintenanceServiceSubmission::class, 'plan_id')->orderByDesc('id');
    }

    public function openCycle(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MaintenanceServiceCycle::class, 'plan_id')->where('open_slot', 1);
    }
}
