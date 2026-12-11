<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

final class MaintenanceDocumentRuleVersion extends Model
{
    protected $table = 'maintenance_document_rule_versions';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'check_interval_months' => 'integer',
            'check_warning_days' => 'integer',
            'expiry_warning_days' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori dokumen kendaraan tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori dokumen kendaraan tidak dapat dihapus.');
        });
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRequirement::class, 'requirement_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function decision(): HasOne
    {
        return $this->hasOne(MaintenanceDocumentRuleDecision::class, 'rule_version_id');
    }
}
