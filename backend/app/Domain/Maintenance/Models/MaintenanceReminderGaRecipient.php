<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceReminderGaRecipient extends Model
{
    protected $table = 'maintenance_reminder_ga_recipients';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori preventive reminder tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori preventive reminder tidak dapat dihapus.');
        });
    }

    public function configVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceReminderConfigVersion::class, 'config_version_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
