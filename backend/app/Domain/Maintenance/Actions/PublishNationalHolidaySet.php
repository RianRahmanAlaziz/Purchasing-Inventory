<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceNationalHoliday;
use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PublishNationalHolidaySet
{
    public function execute(array $data, User $actor): MaintenanceNationalHolidaySet
    {
        Gate::forUser($actor)->authorize('create', MaintenanceNationalHolidaySet::class);
        $data = OperationalCalendarInput::validate($data, OperationalCalendarInput::holidayRules());
        $year = (int) $data['year'];

        if ((int) substr($data['effective_from'], 0, 4) !== $year) {
            throw ValidationException::withMessages(['effective_from' => ['Tanggal efektif harus berada dalam tahun dataset.']]);
        }
        foreach ($data['holidays'] as $index => $holiday) {
            if ((int) substr($holiday['holiday_date'], 0, 4) !== $year) {
                throw ValidationException::withMessages(["holidays.$index.holiday_date" => ['Tanggal libur harus berada dalam tahun dataset.']]);
            }
        }

        return DB::transaction(function () use ($data, $actor, $year): MaintenanceNationalHolidaySet {
            DB::table('maintenance_national_holiday_years')->insertOrIgnore(['year' => $year]);
            DB::table('maintenance_national_holiday_years')->where('year', $year)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor->fresh())->authorize('create', MaintenanceNationalHolidaySet::class);
            OperationalCalendarInput::assertFuture($data['effective_from']);
            $last = MaintenanceNationalHolidaySet::query()->where('year', $year)
                ->orderByDesc('effective_from')->lockForUpdate()->first();

            if ($last !== null && $data['effective_from'] <= $last->effective_from->toDateString()) {
                throw new OperationalCalendarConflict('Tanggal efektif harus setelah dataset terakhir pada tahun tersebut.');
            }

            $set = new MaintenanceNationalHolidaySet();
            $set->year = $year;
            $set->effective_from = $data['effective_from'];
            $set->source_reference = $data['source_reference'];
            $set->verified_complete = true; // Publisher attestation, not external verification.
            $set->published_by = $actor->id;
            $set->published_at = now();
            $set->reason = $data['reason'];
            $set->save();

            foreach ($data['holidays'] as $row) {
                $holiday = new MaintenanceNationalHoliday();
                $holiday->holiday_set_id = $set->id;
                $holiday->holiday_date = $row['holiday_date'];
                $holiday->name = $row['name'];
                $holiday->save();
            }

            return $set->load('holidays');
        }, attempts: 3);
    }
}
