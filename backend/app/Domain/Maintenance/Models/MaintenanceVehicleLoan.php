<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Foundation only: authorized Actions must maintain header and ledger atomically. */
final class MaintenanceVehicleLoan extends Model
{
    public const STATUSES = ['requested', 'approved', 'handed_over', 'returned', 'rejected', 'cancelled'];

    protected $table = 'maintenance_vehicle_loans';
    protected $guarded = ['*'];
    protected $hidden = ['purpose', 'idempotency_key', 'fingerprint', 'outstanding_asset_id'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['planned_start_at' => 'datetime', 'planned_end_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $row): void {
            if (($row->status ?? 'requested') !== 'requested') {
                throw new LogicException('Peminjaman kendaraan baru harus berstatus requested.');
            }
        });
        static::updating(static function (): void {
            throw new LogicException('Perubahan peminjaman kendaraan memerlukan Action workflow yang berizin.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori peminjaman kendaraan tidak dapat dihapus.');
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(MaintenanceAsset::class, 'asset_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function borrower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'borrower_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceVehicleLoanEvent::class, 'vehicle_loan_id')->orderBy('sequence_no');
    }
}
