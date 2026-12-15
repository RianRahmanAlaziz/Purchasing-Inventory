<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class MaintenanceWorkOrderEvidence extends Model
{
    protected $table = 'maintenance_work_order_evidence';
    protected $guarded = ['*'];
    protected $hidden = ['storage_key', 'sha256', 'idempotency_key'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'sequence_no' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Bukti pekerjaan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Bukti pekerjaan tidak dapat dihapus.');
        });
    }
}
