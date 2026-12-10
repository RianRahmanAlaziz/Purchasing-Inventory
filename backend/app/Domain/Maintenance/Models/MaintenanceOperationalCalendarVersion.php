<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class MaintenanceOperationalCalendarVersion extends Model
{
    public const INITIAL_WORKING_DAYS = [1, 2, 3, 4, 5, 6];

    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['working_days' => 'array', 'effective_from' => 'date', 'published_at' => 'datetime'];
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(MaintenanceOperationalCalendar::class, 'calendar_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function event(): HasOne
    {
        return $this->hasOne(MaintenanceOperationalCalendarEvent::class, 'version_id');
    }
}
