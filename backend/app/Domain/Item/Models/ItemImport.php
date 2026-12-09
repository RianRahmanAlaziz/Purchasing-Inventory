<?php

declare(strict_types=1);

namespace App\Domain\Item\Models;

use Illuminate\Database\Eloquent\Model;

final class ItemImport extends Model
{
    protected $fillable = ['idempotency_key', 'fingerprint', 'source_fingerprint', 'actor_id', 'company_id', 'status', 'created_count', 'item_ids'];

    protected function casts(): array
    {
        return ['item_ids' => 'array', 'created_count' => 'integer'];
    }
}
