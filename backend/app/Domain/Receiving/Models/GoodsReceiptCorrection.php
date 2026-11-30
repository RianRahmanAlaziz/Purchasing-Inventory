<?php

declare(strict_types=1);

namespace App\Domain\Receiving\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class GoodsReceiptCorrection extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['request_fingerprint', 'operation_key'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptCorrectionItem::class);
    }
}
