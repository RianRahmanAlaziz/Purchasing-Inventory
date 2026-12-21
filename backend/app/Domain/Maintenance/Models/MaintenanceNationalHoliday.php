<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MaintenanceNationalHoliday extends Model
{
    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }

    public function holidaySet(): BelongsTo
    {
        return $this->belongsTo(MaintenanceNationalHolidaySet::class, 'holiday_set_id');
    }
}
