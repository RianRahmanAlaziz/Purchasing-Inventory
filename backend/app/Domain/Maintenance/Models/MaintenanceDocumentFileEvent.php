<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class MaintenanceDocumentFileEvent extends Model
{
    protected $table = 'maintenance_document_file_events';
    protected $guarded = ['*'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['upload_slot' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Audit file dokumen tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Audit file dokumen tidak dapat dihapus.');
        });
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentFile::class, 'file_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
