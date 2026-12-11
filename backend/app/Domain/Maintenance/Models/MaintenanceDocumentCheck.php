<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Submitted observation; no schedule reset without independent approval. */
final class MaintenanceDocumentCheck extends Model
{
    protected $table = 'maintenance_document_checks';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    public const RESULTS = ['satisfactory', 'issues_found', 'unable_to_verify'];

    protected function casts(): array
    {
        return ['check_date' => 'date', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Histori pemeriksaan dokumen tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Histori pemeriksaan dokumen tidak dapat dihapus.');
        });
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRequirement::class, 'requirement_id');
    }

    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRuleVersion::class, 'rule_version_id');
    }

    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentVersion::class, 'document_version_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function decision(): HasOne
    {
        return $this->hasOne(MaintenanceDocumentCheckDecision::class, 'check_id');
    }
}
