<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use LogicException;

final class MaintenanceDocumentRuleDecision extends Model
{
    protected $table = 'maintenance_document_rule_decisions';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'approved_slot' => 'integer',
            'decided_at' => 'datetime',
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

    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRuleVersion::class, 'rule_version_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
