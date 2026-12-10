<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MaintenanceNationalHolidaySet extends Model
{
    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['year' => 'integer', 'effective_from' => 'date', 'verified_complete' => 'boolean', 'published_at' => 'datetime'];
    }

    public function holidayYear(): BelongsTo
    {
        return $this->belongsTo(MaintenanceNationalHolidayYear::class, 'year', 'year');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(MaintenanceNationalHoliday::class, 'holiday_set_id')->orderBy('holiday_date');
    }
}
