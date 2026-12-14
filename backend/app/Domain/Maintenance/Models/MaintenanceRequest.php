<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Original report, not an authoritative current asset/scope or workflow state. */
final class MaintenanceRequest extends Model
{
    public const SOURCES = ['local', 'smart_salary'];

    protected $table = 'maintenance_requests';
    protected $guarded = ['*'];
    protected $hidden = [
        'idempotency_key', 'fingerprint', 'external_namespace', 'external_ref',
        'reported_requester', 'reported_asset_text', 'description',
    ];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'reported_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Laporan awal maintenance tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Laporan awal maintenance tidak dapat dihapus.');
        });
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reportedAsset(): BelongsTo
    {
        return $this->belongsTo(MaintenanceAsset::class, 'reported_asset_id');
    }

    public function reportedCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'reported_company_id');
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(MaintenanceWorkOrder::class, 'request_id')->orderBy('id');
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(MaintenanceRequestTransition::class, 'request_id')->orderBy('sequence_no');
    }
}
