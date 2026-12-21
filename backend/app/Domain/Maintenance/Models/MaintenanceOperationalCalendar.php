<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MaintenanceOperationalCalendar extends Model
{
    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MaintenanceOperationalCalendarVersion::class, 'calendar_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(MaintenanceOperationalEnrollment::class, 'calendar_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaintenanceOperationalCalendarEvent::class, 'calendar_id')->orderBy('id');
    }
}
