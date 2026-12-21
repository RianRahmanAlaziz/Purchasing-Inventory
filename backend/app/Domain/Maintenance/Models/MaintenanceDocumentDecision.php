<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use LogicException;

final class MaintenanceDocumentDecision extends Model
{
    protected $table = 'maintenance_document_decisions';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return [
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

    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentVersion::class, 'document_version_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
