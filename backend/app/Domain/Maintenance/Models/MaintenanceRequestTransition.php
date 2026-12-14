<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceRequestTransition extends Model
{
    protected $table = 'maintenance_request_transitions';
    protected $guarded = ['*'];
    protected $hidden = ['reason', 'resolution_note', 'idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['sequence_no' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori transisi maintenance request tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori transisi maintenance request tidak dapat dihapus.');
        });
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(MaintenanceWorkOrder::class, 'work_order_id');
    }

    public function reviewedAsset(): BelongsTo
    {
        return $this->belongsTo(MaintenanceAsset::class, 'reviewed_asset_id');
    }

    public function reviewedCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'reviewed_company_id');
    }
}
