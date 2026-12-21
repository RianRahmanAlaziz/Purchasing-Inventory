<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class MaintenanceDocumentRequirement extends Model
{
    protected $table = 'maintenance_document_requirements';
    protected $guarded = ['*'];
    public $timestamps = false;

    public const TYPES = ['kir', 'stnk_registration', 'stnk_annual', 'insurance'];
    public const DEFAULT_CHECK_MONTHS = [
        'kir' => 6,
        'stnk_registration' => 12,
        'stnk_annual' => 12,
        'insurance' => 12,
    ];
    public const DEFAULT_CHECK_WARNING_DAYS = 14;
    public const DEFAULT_EXPIRY_WARNING_DAYS = 30;

    // Absent approved rule means unknown; these defaults never create a rule.

    protected function casts(): array
    {
        return [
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

    public function vehicleProfile(): BelongsTo
    {
        return $this->belongsTo(MaintenanceVehicleProfile::class, 'vehicle_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ruleVersions(): HasMany
    {
        return $this->hasMany(MaintenanceDocumentRuleVersion::class, 'requirement_id')->orderByDesc('effective_from')->orderByDesc('id');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(MaintenanceDocumentCheck::class, 'requirement_id')->orderByDesc('check_date')->orderByDesc('id');
    }

    public function documentVersions(): HasMany
    {
        return $this->hasMany(MaintenanceDocumentVersion::class, 'requirement_id')->orderByDesc('id');
    }
}
