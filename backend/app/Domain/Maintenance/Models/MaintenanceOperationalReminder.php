<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One append-only record of an actual manual follow-up, not a notification job. */
final class MaintenanceOperationalReminder extends Model
{
    protected $guarded = ['*'];

    public $timestamps = false;

    protected $hidden = ['idempotency_key', 'fingerprint'];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori reminder tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori reminder tidak dapat dihapus.');
        });
    }

    protected function casts(): array
    {
        return [
            'obligation_date' => 'date',
            'reminded_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function vehicleProfile(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehicleProfile::class, 'vehicle_profile_id');
    }

    public function calendarVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceOperationalCalendarVersion::class, 'calendar_version_id');
    }

    public function picAssignment(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehiclePicAssignment::class, 'pic_assignment_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
