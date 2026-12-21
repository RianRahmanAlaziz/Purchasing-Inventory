<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable independent decision about an inspection, not document validity. */
final class MaintenanceDocumentCheckDecision extends Model
{
    protected $table = 'maintenance_document_check_decisions';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Keputusan pemeriksaan dokumen tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Keputusan pemeriksaan dokumen tidak dapat dihapus.');
        });
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentRequirement::class, 'requirement_id');
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentCheck::class, 'check_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
