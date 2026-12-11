<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceReminderDelivery extends Model
{
    protected $table = 'maintenance_reminder_deliveries';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['repeat_slot' => 'integer', 'scheduled_for' => 'date', 'created_at' => 'datetime'];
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

    public function signal(): BelongsTo
    {
        return $this->belongsTo(MaintenanceReminderSignal::class, 'signal_id');
    }

    public function configVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceReminderConfigVersion::class, 'config_version_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function picAssignment(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehiclePicAssignment::class, 'pic_assignment_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceReminderEvent::class, 'delivery_id')->orderByDesc('id');
    }
}
