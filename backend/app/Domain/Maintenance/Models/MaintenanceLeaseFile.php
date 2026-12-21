<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class MaintenanceLeaseFile extends Model
{
    protected $table = 'maintenance_lease_files';

    protected $guarded = ['*'];

    protected $hidden = [
        'storage_key',
        'sha256',
        'idempotency_key',
    ];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Metadata kontrak tidak dapat diubah.');
        });

        self::deleting(static function (): void {
            throw new LogicException('Dokumen kontrak tidak dapat dihapus.');
        });
    }
}
