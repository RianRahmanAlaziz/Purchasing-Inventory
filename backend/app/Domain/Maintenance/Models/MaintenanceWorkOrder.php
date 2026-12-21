<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Foundation only: future authorized Actions must maintain status and ledger atomically. */
final class MaintenanceWorkOrder extends Model
{
    public const STATUSES = ['draft', 'assigned', 'in_progress', 'completed', 'closed', 'cancelled'];
    public const WORK_TYPES = ['corrective', 'preventive', 'inspection'];

    protected $table = 'maintenance_work_orders';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint', 'non_cancelled_request_id', 'scope_description'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $row): void {
            if (($row->status ?? 'draft') !== 'draft') {
                throw new LogicException('Work Order baru harus berstatus draft.');
            }
        });
        static::updating(static function (): void {
            throw new LogicException('Perubahan Work Order memerlukan Action workflow yang berizin.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori Work Order tidak dapat dihapus.');
        });
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'request_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(MaintenanceAsset::class, 'asset_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(MaintenanceWorkOrderPart::class, 'work_order_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceWorkOrderEvent::class, 'work_order_id')->orderBy('sequence_no');
    }
}
