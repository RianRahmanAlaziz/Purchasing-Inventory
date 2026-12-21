<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceReminderSignal extends Model
{
    protected $hidden = ['signal_key', 'details'];
    protected $table = 'maintenance_reminder_signals';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['as_of_date' => 'date', 'created_at' => 'datetime', 'details' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori preventive reminder tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori preventive reminder tidak dapat dihapus.');
        });
    }

    public function ownerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'owner_company_id');
    }

    public function vehicleProfile(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehicleProfile::class, 'vehicle_profile_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(MaintenanceAsset::class, 'asset_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceCycle::class, 'cycle_id');
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRequirement::class, 'requirement_id');
    }

    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentVersion::class, 'document_version_id');
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentCheck::class, 'check_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MaintenanceReminderDelivery::class, 'signal_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceReminderEvent::class, 'signal_id')->orderByDesc('id');
    }
}
