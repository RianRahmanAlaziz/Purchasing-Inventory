<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceVehicleLoanEvent extends Model
{
    protected $table = 'maintenance_vehicle_loan_events';
    protected $guarded = ['*'];
    protected $hidden = ['reason', 'condition_note', 'idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['sequence_no' => 'integer', 'odometer_km' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori event peminjaman kendaraan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori event peminjaman kendaraan tidak dapat dihapus.');
        });
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehicleLoan::class, 'vehicle_loan_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
