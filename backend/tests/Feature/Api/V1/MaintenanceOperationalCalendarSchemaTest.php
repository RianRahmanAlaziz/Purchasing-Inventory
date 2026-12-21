<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Actions\DeleteCompany;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceNationalHoliday;
use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Domain\Maintenance\Models\MaintenanceNationalHolidayYear;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarEvent;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarVersion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceOperationalCalendarSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function company(): Company
    {
        return Company::query()->create(['name' => 'PT Calendar '.Str::random(16)]);
    }

    private function calendar(?Company $company = null): MaintenanceOperationalCalendar
    {
        $company ??= $this->company();
        $actor = User::factory()->create();
        $calendar = new MaintenanceOperationalCalendar();
        $calendar->company_id = $company->id;
        $calendar->created_by = $actor->id;
        $calendar->created_at = now();
        $calendar->save();

        return $calendar;
    }

    private function version(MaintenanceOperationalCalendar $calendar, string $date = '2027-01-01', array $days = [1, 2, 3, 4, 5, 6]): MaintenanceOperationalCalendarVersion
    {
        $version = new MaintenanceOperationalCalendarVersion();
        $version->calendar_id = $calendar->id;
        $version->effective_from = $date;
        $version->working_days = $days;
        $version->published_by = $calendar->created_by;
        $version->published_at = now();
        $version->reason = 'Fixture schema, bukan publikasi resmi.';
        $version->save();

        return $version;
    }

    private function event(MaintenanceOperationalCalendarVersion $version): MaintenanceOperationalCalendarEvent
    {
        $event = new MaintenanceOperationalCalendarEvent();
        $event->calendar_id = $version->calendar_id;
        $event->version_id = $version->id;
        $event->actor_id = $version->published_by;
        $event->action = 'created';
        $event->before_payload = null;
        $event->after_payload = ['working_days' => $version->working_days];
        $event->reason = 'Fixture audit schema.';
        $event->created_at = now();
        $event->save();

        return $event;
    }

    private function holidaySet(string $effective = '2027-01-01'): MaintenanceNationalHolidaySet
    {
        $year = (int) substr($effective, 0, 4);
        DB::table('maintenance_national_holiday_years')->insertOrIgnore(['year' => $year]);
        $set = new MaintenanceNationalHolidaySet();
        $set->year = $year;
        $set->effective_from = $effective;
        $set->source_reference = 'Fixture synthetic holiday dataset; not an official source.';
        $set->published_by = User::factory()->create()->id;
        $set->published_at = now();
        $set->reason = 'Fixture dataset for schema test.';
        $set->save();

        return $set->refresh();
    }

    private function holiday(MaintenanceNationalHolidaySet $set, string $date = '2027-01-01'): MaintenanceNationalHoliday
    {
        $holiday = new MaintenanceNationalHoliday();
        $holiday->holiday_set_id = $set->id;
        $holiday->holiday_date = $date;
        $holiday->name = 'Synthetic test holiday';
        $holiday->save();

        return $holiday;
    }

    private function assertMysqlError(int $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertSame($code, (int) ($exception->errorInfo[1] ?? 0));
        }
    }

    public function test_calendar_tables_and_guarded_models_exist(): void
    {
        foreach ([
            MaintenanceOperationalCalendar::class,
            MaintenanceOperationalCalendarVersion::class,
            MaintenanceOperationalCalendarEvent::class,
            MaintenanceNationalHolidayYear::class,
            MaintenanceNationalHolidaySet::class,
            MaintenanceNationalHoliday::class,
        ] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()), $class);
            $this->assertSame(['*'], $model->getGuarded());
        }
    }

    public function test_each_company_can_have_its_own_calendar_and_versions(): void
    {
        $first = $this->calendar();
        $second = $this->calendar();
        $original = $this->version($first);
        $next = $this->version($first, '2027-02-01', [1, 2, 3, 4, 5]);
        $other = $this->version($second, '2027-01-01', [1, 3, 5, 7]);
        $audit = $this->event($original);

        $this->assertNotSame($first->company_id, $second->company_id);
        $this->assertSame($first->company_id, $first->company->id);
        $this->assertCount(2, $first->versions);
        $this->assertSame([1, 2, 3, 4, 5, 6], $original->fresh()->working_days);
        $this->assertSame([1, 2, 3, 4, 5], $next->fresh()->working_days);
        $this->assertSame([1, 3, 5, 7], $other->fresh()->working_days);
        $this->assertSame('2027-02-01', $next->fresh()->effective_from->toDateString());
        $this->assertSame($first->id, $next->calendar->id);
        $this->assertSame($audit->id, $original->event->id);
        $this->assertSame($original->id, $audit->version->id);
        $this->assertSame(['working_days' => [1, 2, 3, 4, 5, 6]], $audit->fresh()->after_payload);
        $this->assertSame($first->created_by, $audit->actor->id);
    }

    public function test_company_calendar_is_unique(): void
    {
        $calendar = $this->calendar();
        $this->assertMysqlError(1062, fn () => $this->calendar($calendar->company));
    }

    public function test_effective_date_is_unique_per_calendar(): void
    {
        $calendar = $this->calendar();
        $this->version($calendar);
        $this->assertMysqlError(1062, fn () => $this->version($calendar));
    }

    public function test_one_audit_event_per_version(): void
    {
        $version = $this->version($this->calendar());
        $this->event($version);
        $this->assertMysqlError(1062, fn () => $this->event($version));
    }

    public function test_holiday_year_sets_and_details_are_versioned_and_unverified_by_default(): void
    {
        $first = $this->holidaySet();
        $second = $this->holidaySet('2027-02-01');
        $holiday = $this->holiday($first);
        $this->holiday($second);

        $this->assertFalse($first->verified_complete);
        $this->assertFalse($second->verified_complete);
        $this->assertSame(2027, $first->holidayYear->year);
        $this->assertCount(2, $first->holidayYear->sets);
        $this->assertSame($holiday->id, $first->holidays->sole()->id);
        $this->assertSame('2027-01-01', $holiday->fresh()->holiday_date->toDateString());
        $this->assertSame($first->id, $holiday->holidaySet->id);
        $this->assertSame($first->published_by, $first->publisher->id);
    }

    public function test_holiday_set_and_detail_reject_duplicate_dates(): void
    {
        $set = $this->holidaySet();
        $this->holiday($set);
        $this->assertMysqlError(1062, fn () => $this->holidaySet());
        $this->assertMysqlError(1062, fn () => $this->holiday($set));
    }

    public function test_foreign_keys_protect_calendar_and_holiday_history(): void
    {
        $calendar = $this->calendar();
        $version = $this->version($calendar);
        $this->event($version);
        $set = $this->holidaySet();
        $this->holiday($set);

        $this->assertMysqlError(1451, fn () => DB::table('companies')->where('id', $calendar->company_id)->delete());
        $this->assertMysqlError(1451, fn () => DB::table('users')->where('id', $calendar->created_by)->delete());
        $this->assertMysqlError(1451, fn () => $calendar->delete());
        $this->assertMysqlError(1451, fn () => $version->delete());
        $this->assertMysqlError(1451, fn () => $set->delete());
        $this->assertMysqlError(1451, fn () => $set->holidayYear->delete());
    }

    public function test_company_soft_delete_action_preserves_calendar_even_without_assets(): void
    {
        $company = $this->company();
        $calendar = $this->calendar($company);
        $this->assertFalse(app(DeleteCompany::class)->execute($company));
        $this->assertNull($company->fresh()->deleted_at);
        $this->assertDatabaseHas('maintenance_operational_calendars', ['id' => $calendar->id]);

        $empty = $this->company();
        $this->assertTrue(app(DeleteCompany::class)->execute($empty));
        $this->assertSoftDeleted('companies', ['id' => $empty->id]);
    }

    public function test_rollback_refuses_to_drop_history_before_any_ddl(): void
    {
        $before = [];
        foreach (['office_assets', 'asset_events', 'stock_movements', 'inventory_balances'] as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $calendar = $this->calendar();
        $this->event($this->version($calendar));
        $this->holiday($this->holidaySet());

        $migration = require database_path('migrations/2026_12_10_090001_create_maintenance_operational_calendar_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must reject existing history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }

        foreach ([
            'maintenance_operational_calendars', 'maintenance_operational_calendar_versions',
            'maintenance_operational_calendar_events', 'maintenance_national_holiday_years',
            'maintenance_national_holiday_sets', 'maintenance_national_holidays',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertDatabaseHas('maintenance_operational_calendars', ['id' => $calendar->id]);
        foreach ($before as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
        }
    }
}
