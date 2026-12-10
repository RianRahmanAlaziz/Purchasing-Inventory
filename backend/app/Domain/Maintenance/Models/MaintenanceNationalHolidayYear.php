<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MaintenanceNationalHolidayYear extends Model
{
    protected $primaryKey = 'year';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'int';

    protected $guarded = ['*'];

    public function sets(): HasMany
    {
        return $this->hasMany(MaintenanceNationalHolidaySet::class, 'year', 'year');
    }
}
