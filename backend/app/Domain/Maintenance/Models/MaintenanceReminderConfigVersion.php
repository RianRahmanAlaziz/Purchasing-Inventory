<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceReminderConfigVersion extends Model
{
    public const CHANNEL = 'in_app';
    public const TIMEZONE = 'Asia/Jakarta';
    public const SCAN_TIME = '08:00';
    public const REPEAT_DAYS = 7;
    public const DEFAULT_MAX_ATTEMPTS = 3;
    protected $table = 'maintenance_reminder_config_versions';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'enabled' => 'boolean', 'repeat_days' => 'integer', 'max_attempts' => 'integer', 'published_at' => 'datetime'];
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

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function gaRecipients(): HasMany
    {
        return $this->hasMany(MaintenanceReminderGaRecipient::class, 'config_version_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MaintenanceReminderDelivery::class, 'config_version_id');
    }
}
