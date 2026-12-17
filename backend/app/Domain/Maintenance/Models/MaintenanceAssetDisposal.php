<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MaintenanceAssetDisposal extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['idempotency_key', 'fingerprint', 'reserved_asset_id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceAssetDisposalEvent::class, 'disposal_id')->orderBy('sequence_no');
    }
}

