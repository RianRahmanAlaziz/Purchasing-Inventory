<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;

final class MaintenanceAssetDisposalEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['idempotency_key', 'fingerprint'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'sequence_no' => 'integer'];
    }
}

