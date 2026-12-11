<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceReminderEvent extends Model
{
    public const EVENTS = ['blocked_no_recipient', 'queued', 'attempt_started', 'retryable_failure', 'sent', 'failed', 'suppressed'];
    protected $table = 'maintenance_reminder_events';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['attempt_no' => 'integer', 'terminal_slot' => 'integer', 'outcome_slot' => 'integer', 'blocked_day' => 'date', 'created_at' => 'datetime'];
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

    public function signal(): BelongsTo
    {
        return $this->belongsTo(MaintenanceReminderSignal::class, 'signal_id');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(MaintenanceReminderDelivery::class, 'delivery_id');
    }
}
