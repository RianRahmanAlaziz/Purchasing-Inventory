<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class MaintenanceCompanyScopeMode extends Model
{
    protected $table = 'maintenance_company_scope_modes';

    protected $guarded = ['*'];

    protected $hidden = ['idempotency_key', 'fingerprint'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['sequence_no' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Histori mode akses PT immutable.'));
        self::deleting(fn () => throw new LogicException('Histori mode akses PT immutable.'));
    }
}
