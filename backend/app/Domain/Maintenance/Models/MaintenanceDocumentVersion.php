<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

final class MaintenanceDocumentVersion extends Model
{
    protected $table = 'maintenance_document_versions';
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key', 'fingerprint'];
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'valid_from' => 'date',
            'expires_on' => 'date',
            'valid_from_at_utc' => 'datetime',
            'expires_at_utc' => 'datetime',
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

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(MaintenanceDocumentVersion::class, 'previous_version_id');
    }

    public function ownerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'owner_company_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function file(): HasOne
    {
        return $this->hasOne(MaintenanceDocumentFile::class, 'document_version_id');
    }

    public function decision(): HasOne
    {
        return $this->hasOne(MaintenanceDocumentDecision::class, 'document_version_id');
    }
}
