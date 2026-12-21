<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class MaintenanceAtkProcurementProposal extends Model
{
    protected $table = 'maintenance_atk_procurement_proposals';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['stock_snapshot' => 'decimal:3', 'minimum_snapshot' => 'decimal:3',
            'quantity' => 'decimal:3', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori usulan pengadaan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori usulan pengadaan tidak dapat dihapus.');
        });
    }
}
