<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use LogicException;

/** A single-date, single-report memo. Never use for write-side current reads. */
final class ComplianceReportCalendarCache
{
    private array $entries = [];

    public function __construct(
        private readonly ResolveOperationalCalendarDay $calendarDay,
        private readonly string $date,
    ) {}

    public function resolve(?int $calendarId, string $date): array
    {
        if ($date !== $this->date) {
            throw new LogicException('Calendar cache cannot be reused across report dates.');
        }
        $key = $calendarId ?? 0;
        if (! array_key_exists($key, $this->entries)) {
            $calendar = $calendarId === null ? null : MaintenanceOperationalCalendar::query()->find($calendarId);
            $this->entries[$key] = [$calendar, $this->calendarDay->resolveCalendar($calendar, $date)];
        }

        return $this->entries[$key];
    }
}
