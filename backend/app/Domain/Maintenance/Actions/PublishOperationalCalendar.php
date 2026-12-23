<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarEvent;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarVersion;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PublishOperationalCalendar
{
    public function create(array $data, User $actor): MaintenanceOperationalCalendarVersion
    {
        Gate::forUser($actor)->authorize('create', MaintenanceOperationalCalendar::class);
        $data = OperationalCalendarInput::validate($data, OperationalCalendarInput::calendarRules(true));

        return DB::transaction(function () use ($data, $actor): MaintenanceOperationalCalendarVersion {
            $company = Company::query()->lockForUpdate()->find((int) $data['company_id']);
            if ($company === null) {
                throw ValidationException::withMessages(['company_id' => ['PT tidak tersedia.']]);
            }
            Gate::forUser($actor->fresh())->authorize('create', MaintenanceOperationalCalendar::class);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($actor, (int) $company->id);
            OperationalCalendarInput::assertFuture($data['effective_from']);

            if (MaintenanceOperationalCalendar::query()->where('company_id', $company->id)->lockForUpdate()->first() !== null) {
                throw new OperationalCalendarConflict('Kalender PT sudah tersedia.');
            }

            $calendar = new MaintenanceOperationalCalendar;
            $calendar->company_id = $company->id;
            $calendar->created_by = $actor->id;
            $calendar->created_at = now();
            $calendar->save();

            return $this->append($calendar, $data, $actor, null);
        }, attempts: 3);
    }

    public function publish(int $calendarId, array $data, User $actor): MaintenanceOperationalCalendarVersion
    {
        Gate::forUser($actor)->authorize('create', MaintenanceOperationalCalendar::class);
        $data = OperationalCalendarInput::validate($data, OperationalCalendarInput::calendarRules(false));

        return DB::transaction(function () use ($calendarId, $data, $actor): MaintenanceOperationalCalendarVersion {
            // Match DeleteCompany: lock Company before calendar, then version.
            $companyId = MaintenanceOperationalCalendar::query()->whereKey($calendarId)->value('company_id');
            abort_if($companyId === null, 404);
            if (Company::query()->lockForUpdate()->find($companyId) === null) {
                throw new OperationalCalendarConflict('PT kalender tidak aktif.');
            }
            $calendar = MaintenanceOperationalCalendar::query()->lockForUpdate()->findOrFail($calendarId);
            Gate::forUser($actor->fresh())->authorize('publish', $calendar);
            OperationalCalendarInput::assertFuture($data['effective_from']);

            $last = $calendar->versions()->orderByDesc('effective_from')->lockForUpdate()->first();
            if ($last === null) {
                throw new OperationalCalendarConflict('Kalender tanpa versi awal memerlukan rekonsiliasi.');
            }
            if ($data['effective_from'] <= $last->effective_from->toDateString()) {
                throw new OperationalCalendarConflict('Tanggal efektif harus setelah versi terakhir yang dipublikasikan.');
            }

            return $this->append($calendar, $data, $actor, $last);
        }, attempts: 3);
    }

    private function append(MaintenanceOperationalCalendar $calendar, array $data, User $actor, ?MaintenanceOperationalCalendarVersion $last): MaintenanceOperationalCalendarVersion
    {
        $days = array_map('intval', $data['working_days'] ?? MaintenanceOperationalCalendarVersion::INITIAL_WORKING_DAYS);
        sort($days, SORT_NUMERIC);

        $version = new MaintenanceOperationalCalendarVersion;
        $version->calendar_id = $calendar->id;
        $version->effective_from = $data['effective_from'];
        $version->working_days = $days;
        $version->published_by = $actor->id;
        $version->published_at = now();
        $version->reason = $data['reason'];
        $version->save();

        $event = new MaintenanceOperationalCalendarEvent;
        $event->calendar_id = $calendar->id;
        $event->version_id = $version->id;
        $event->actor_id = $actor->id;
        $event->action = $last === null ? 'created' : 'published';
        $event->before_payload = $last === null ? null : $this->snapshot($last);
        $event->after_payload = $this->snapshot($version);
        $event->reason = $version->reason;
        $event->created_at = now();
        $event->save();

        return $version->load('event');
    }

    private function snapshot(MaintenanceOperationalCalendarVersion $version): array
    {
        return [
            'id' => $version->id,
            'effective_from' => $version->effective_from->toDateString(),
            'working_days' => $version->working_days,
        ];
    }
}
