<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class MaintenanceUserCompanyScope extends Model
{
    protected $table = 'maintenance_user_company_scopes';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;
    protected function casts(): array
    {
        return ['is_granted' => 'boolean', 'sequence_no' => 'integer', 'created_at' => 'datetime'];
    }
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Histori akses PT immutable.'));
        static::deleting(fn () => throw new LogicException('Histori akses PT immutable.'));
    }
}
