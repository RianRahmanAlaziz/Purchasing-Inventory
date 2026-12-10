<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A single immutable final decision per evidence submission. */
final class MaintenanceServiceDecision extends Model
{
    protected $table = 'maintenance_service_decisions';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'previous_due' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Keputusan servis tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Keputusan servis tidak dapat dihapus.');
        });
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceSubmission::class, 'submission_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function serviceRecord(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceRecord::class, 'service_record_id');
    }

    public function successorCycle(): BelongsTo
    {
        return $this->belongsTo(MaintenanceServiceCycle::class, 'successor_cycle_id');
    }
}
