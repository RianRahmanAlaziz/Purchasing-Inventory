<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MaintenanceOperationalCalendarEvent extends Model
{
    protected $guarded = ['*'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['before_payload' => 'array', 'after_payload' => 'array', 'created_at' => 'datetime'];
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(MaintenanceOperationalCalendar::class, 'calendar_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(MaintenanceOperationalCalendarVersion::class, 'version_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
