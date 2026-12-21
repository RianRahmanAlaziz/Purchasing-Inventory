<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceDocumentFile extends Model
{
    public const DISK = 'maintenance_private';
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    protected $table = 'maintenance_document_files';
    protected $guarded = ['*'];
    protected $hidden = ['storage_key', 'sha256'];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Metadata file dokumen tidak dapat diubah.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Metadata file dokumen tidak dapat dihapus.');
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

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceDocumentFileEvent::class, 'file_id')->orderByDesc('id');
    }
}
