<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\PublishNationalHolidaySet;
use App\Domain\Maintenance\Actions\PublishOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceNationalHoliday;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarEvent;
use App\Domain\Maintenance\Queries\ResolveOperationalCalendarDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceOperationalCalendarApiTest extends TestCase
{
    use DatabaseTransactions;

    private const CAL = '/api/v1/maintenance/operational-calendars';
    private const HOL = '/api/v1/maintenance/national-holiday-sets';
    private const VIEW = ['maintenance.calendars.view', 'maintenance.vehicles.view-all-companies'];
    private const MANAGE = ['maintenance.calendars.manage', 'maintenance.vehicles.manage-all-companies'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(array_merge(self::VIEW, self::MANAGE));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(?array $permissions = null): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('calendar_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? array_merge(self::VIEW, self::MANAGE));
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function company(): Company
    {
        return Company::query()->create(['name' => 'PT Calendar '.Str::random(16)]);
    }

    private function calendarPayload(Company $company, array $override = []): array
    {
        return array_replace([
            'company_id' => $company->id,
            'effective_from' => '2027-01-01',
            'reason' => 'Konfigurasi kalender operasional awal.',
        ], $override);
    }

    private function createCalendar(Company $company, array $override = []): TestResponse
    {
        return $this->postJson(self::CAL, $this->calendarPayload($company, $override));
    }

    private function versionPayload(array $override = []): array
    {
        return array_replace([
            'effective_from' => '2027-02-01',
            'working_days' => [1, 2, 3, 4, 5],
            'reason' => 'Perubahan jadwal operasional perusahaan.',
        ], $override);
    }

    private function holidayPayload(array $override = []): array
    {
        // Synthetic examples only, not a real Indonesian holiday dataset.
        return array_replace([
            'year' => 2027, 'effective_from' => '2027-01-01',
            'source_reference' => 'Synthetic fixture source, not official calendar.',
            'verified_complete' => true, 'reason' => 'Dataset sintetis untuk pengujian.',
            'holidays' => [['holiday_date' => '2027-01-04', 'name' => 'Synthetic holiday']],
        ], $override);
    }

    private function day(Company $company, string $date): array
    {
        return app(ResolveOperationalCalendarDay::class)->resolve((int) $company->id, $date);
    }

    public function test_guest_is_unauthorized(): void
    {
        $this->getJson(self::CAL)->assertUnauthorized();
        $this->getJson(self::HOL)->assertUnauthorized();
        $this->postJson(self::CAL, [])->assertUnauthorized();
        $this->postJson(self::HOL, [])->assertUnauthorized();
    }

    public function test_calendar_permission_and_global_scope_are_required(): void
    {
        $company = $this->company();
        foreach (['maintenance.calendars.view', 'maintenance.vehicles.view-all-companies'] as $permission) {
            $this->signIn([$permission]);
            $this->getJson(self::CAL)->assertForbidden();
            $this->getJson(self::HOL)->assertForbidden();
        }
        foreach (['maintenance.calendars.manage', 'maintenance.vehicles.manage-all-companies'] as $permission) {
            $actor = $this->signIn([$permission]);
            $actor->default_company_id = $company->id;
            $actor->save();
            $this->createCalendar($company)->assertForbidden();
            $this->postJson(self::HOL, $this->holidayPayload())->assertForbidden();
        }
        $this->assertDatabaseCount('maintenance_operational_calendars', 0);
        $this->assertDatabaseCount('maintenance_national_holiday_sets', 0);
    }

    public function test_create_default_schedule_with_server_owned_audit(): void
    {
        $actor = $this->signIn();
        $company = $this->company();
        $data = $this->createCalendar($company)->assertCreated()
            ->assertJsonPath('data.working_days', [1, 2, 3, 4, 5, 6])
            ->assertJsonPath('data.published_by', $actor->id)
            ->assertJsonPath('data.event.action', 'created')
            ->assertJsonPath('data.event.actor_id', $actor->id)
            ->assertJsonPath('data.event.before_payload', null)
            ->json('data');
        $this->assertDatabaseHas('maintenance_operational_calendars', ['id' => $data['calendar_id'], 'company_id' => $company->id]);
        $this->assertDatabaseCount('maintenance_operational_calendar_events', 1);
    }

    public function test_company_specific_versions_and_history_are_independent(): void
    {
        $this->signIn();
        $a = $this->company();
        $b = $this->company();
        $first = $this->createCalendar($a)->assertCreated()->json('data');
        $second = $this->createCalendar($b, ['working_days' => [7, 3, 1]])->assertCreated()
            ->assertJsonPath('data.working_days', [1, 3, 7])->json('data');
        $url = self::CAL.'/'.$first['calendar_id'].'/versions';
        $this->postJson($url, $this->versionPayload())->assertCreated()
            ->assertJsonPath('data.event.action', 'published')
            ->assertJsonPath('data.event.before_payload.id', $first['id'])
            ->assertJsonPath('data.event.after_payload.working_days', [1, 2, 3, 4, 5]);
        $this->getJson($url.'?per_page=1')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.effective_from', '2027-02-01');
        $this->getJson($url.'?per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.working_days', [1, 2, 3, 4, 5, 6]);
        $this->getJson(self::CAL.'?company_id='.$b->id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second['calendar_id'])
            ->assertJsonPath('data.0.versions_count', 1);
    }

    public function test_duplicate_master_and_non_increasing_version_dates_conflict(): void
    {
        $this->signIn();
        $company = $this->company();
        $id = $this->createCalendar($company)->assertCreated()->json('data.calendar_id');
        $this->createCalendar($company)->assertStatus(409);
        $url = self::CAL.'/'.$id.'/versions';
        $this->postJson($url, $this->versionPayload())->assertCreated();
        foreach (['2027-02-01', '2027-01-15', '2026-12-10'] as $date) {
            $this->postJson($url, $this->versionPayload(['effective_from' => $date]))->assertStatus(409);
        }
        $this->assertDatabaseCount('maintenance_operational_calendar_versions', 2);
        $this->assertDatabaseCount('maintenance_operational_calendar_events', 2);
    }

    public function test_effective_date_uses_local_day_not_utc_day(): void
    {
        $this->signIn();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 17:00:00', 'UTC'));
        $company = $this->company();
        $this->createCalendar($company, ['effective_from' => '2026-12-11'])->assertStatus(409);
        $this->createCalendar($company, ['effective_from' => '2026-12-12'])->assertCreated();
    }

    public function test_invalid_days_and_spoofed_fields_are_rejected(): void
    {
        $this->signIn();
        $company = $this->company();
        foreach ([[], [0], [8], [1, '1'], ['monday' => 1], [1.5]] as $days) {
            $this->createCalendar($company, ['working_days' => $days])->assertUnprocessable();
        }
        $this->createCalendar($company, ['published_by' => 999])->assertUnprocessable()->assertJsonValidationErrors('published_by');
        $this->createCalendar($company, ['effective_from' => '2027-02-30'])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->assertDatabaseCount('maintenance_operational_calendars', 0);
    }

    public function test_deleted_company_and_mutable_routes_are_rejected(): void
    {
        $this->signIn();
        $deleted = $this->company();
        $deleted->delete();
        $this->createCalendar($deleted)->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $company = $this->company();
        $id = $this->createCalendar($company)->assertCreated()->json('data.calendar_id');
        $url = self::CAL.'/'.$id.'/versions';
        $this->patchJson($url, $this->versionPayload())->assertStatus(405);
        $this->deleteJson($url)->assertStatus(405);
        $this->postJson($url, $this->versionPayload(['company_id' => $deleted->id]))->assertUnprocessable();
    }

    public function test_holiday_publication_records_attestation_actor_and_detail(): void
    {
        $actor = $this->signIn();
        $id = $this->postJson(self::HOL, $this->holidayPayload())->assertCreated()
            ->assertJsonPath('data.verified_complete', true)
            ->assertJsonPath('data.published_by', $actor->id)
            ->assertJsonPath('data.holidays.0.name', 'Synthetic holiday')->json('data.id');
        $this->getJson(self::HOL.'?year=2027')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.holidays_count', 1);
        $this->getJson(self::HOL.'/'.$id)->assertOk()->assertJsonPath('data.holidays.0.holiday_date', '2027-01-04');
    }

    public function test_holiday_requires_source_attestation_and_valid_unique_dates(): void
    {
        $this->signIn();
        foreach ([
            ['verified_complete' => false], ['source_reference' => ''],
            ['effective_from' => '2028-01-01'],
            ['holidays' => [['holiday_date' => '2028-01-01', 'name' => 'Out of year']]],
            ['holidays' => [['holiday_date' => '2027-01-04', 'name' => 'A'], ['holiday_date' => '2027-01-04', 'name' => 'B']]],
            ['holidays' => [['holiday_date' => '2027-01-04', 'name' => 'A', 'is_collective_leave' => true]]],
            ['published_by' => 999],
        ] as $override) {
            $this->postJson(self::HOL, $this->holidayPayload($override))->assertUnprocessable();
        }
        $this->assertDatabaseCount('maintenance_national_holiday_sets', 0);
    }

    public function test_holiday_versions_cannot_be_backdated_or_overwritten(): void
    {
        $this->signIn();
        $first = $this->postJson(self::HOL, $this->holidayPayload())->assertCreated()->json('data.id');
        $this->postJson(self::HOL, $this->holidayPayload(['effective_from' => '2027-02-01', 'holidays' => []]))->assertCreated();
        $this->postJson(self::HOL, $this->holidayPayload(['effective_from' => '2027-01-15']))->assertStatus(409);
        $this->postJson(self::HOL, $this->holidayPayload(['year' => 2026, 'effective_from' => '2026-12-10', 'holidays' => []]))->assertStatus(409);
        $this->getJson(self::HOL.'/'.$first)->assertOk()->assertJsonCount(1, 'data.holidays');
        $this->assertDatabaseCount('maintenance_national_holiday_sets', 2);
    }

    public function test_resolver_preserves_calendar_versions_and_configurable_sunday(): void
    {
        $this->signIn();
        $company = $this->company();
        $id = $this->createCalendar($company)->assertCreated()->json('data.calendar_id');
        $this->postJson(self::CAL.'/'.$id.'/versions', $this->versionPayload(['working_days' => [1, 2, 3, 4, 5, 7]]))->assertCreated();
        $this->postJson(self::HOL, $this->holidayPayload())->assertCreated();
        $this->assertSame('working_day', $this->day($company, '2027-01-02')['day_status']); // Sat
        $this->assertSame('not_required', $this->day($company, '2027-01-03')['day_status']); // Sun
        $this->assertSame('not_required', $this->day($company, '2027-02-06')['day_status']); // Sat
        $this->assertSame('working_day', $this->day($company, '2027-02-07')['day_status']); // Sun
        $this->assertSame('unknown', $this->day($this->company(), '2027-01-02')['day_status']);
    }

    public function test_resolver_holiday_override_and_missing_year_fail_closed(): void
    {
        $this->signIn();
        $company = $this->company();
        $this->createCalendar($company)->assertCreated();
        $this->assertSame('holiday_calendar_not_ready', $this->day($company, '2027-01-04')['reason_code']);
        $this->assertSame('non_working_day', $this->day($company, '2027-01-03')['reason_code']);
        $this->postJson(self::HOL, $this->holidayPayload())->assertCreated();
        $this->assertSame('national_holiday', $this->day($company, '2027-01-04')['reason_code']);
        $this->assertSame('working_day', $this->day($company, '2027-01-05')['day_status']);
        $this->assertSame('unknown', $this->day($company, '2028-01-03')['day_status']);
        $this->assertSame('calendar_not_configured', $this->day($company, '2026-12-31')['reason_code']);
    }

    public function test_resolver_uses_holiday_set_effective_on_evaluated_date(): void
    {
        $this->signIn();
        $company = $this->company();
        $this->createCalendar($company)->assertCreated();
        $first = $this->postJson(self::HOL, $this->holidayPayload([
            'effective_from' => '2027-01-03',
            'holidays' => [['holiday_date' => '2027-01-04', 'name' => 'Synthetic holiday A'], ['holiday_date' => '2027-02-01', 'name' => 'Synthetic holiday B']],
        ]))->assertCreated()->json('data.id');
        $second = $this->postJson(self::HOL, $this->holidayPayload(['effective_from' => '2027-02-01', 'holidays' => []]))->assertCreated()->json('data.id');
        $this->assertSame('unknown', $this->day($company, '2027-01-02')['day_status']);
        $old = $this->day($company, '2027-01-04');
        $new = $this->day($company, '2027-02-01');
        $this->assertSame($first, $old['holiday_set_id']);
        $this->assertSame('not_required', $old['day_status']);
        $this->assertSame($second, $new['holiday_set_id']);
        $this->assertSame('working_day', $new['day_status']);
    }

    private function failCreateEvent(string $model, callable $operation): void
    {
        $original = $model::getEventDispatcher();
        $this->assertNotNull($original);
        $model::setEventDispatcher(clone $original);
        $model::creating(static function (): void {
            throw new \RuntimeException('Injected calendar persistence failure');
        });
        try {
            $operation();
            $this->fail('Expected injected failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected calendar persistence failure', $exception->getMessage());
        } finally {
            $model::setEventDispatcher($original);
        }
    }

    public function test_calendar_creation_and_publication_rollback_on_audit_failure(): void
    {
        $actor = $this->signIn();
        $company = $this->company();
        $action = app(PublishOperationalCalendar::class);
        $this->failCreateEvent(MaintenanceOperationalCalendarEvent::class, fn () => $action->create($this->calendarPayload($company), $actor));
        foreach (['maintenance_operational_calendars', 'maintenance_operational_calendar_versions', 'maintenance_operational_calendar_events'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $id = $this->createCalendar($company)->assertCreated()->json('data.calendar_id');
        $this->failCreateEvent(MaintenanceOperationalCalendarEvent::class, fn () => $action->publish($id, $this->versionPayload(), $actor));
        $this->assertDatabaseCount('maintenance_operational_calendar_versions', 1);
        $this->assertDatabaseCount('maintenance_operational_calendar_events', 1);
        $this->postJson(self::CAL.'/'.$id.'/versions', $this->versionPayload())->assertCreated();
    }

    public function test_holiday_publication_rolls_back_year_and_set_on_detail_failure(): void
    {
        $actor = $this->signIn();
        $this->failCreateEvent(MaintenanceNationalHoliday::class, fn () => app(PublishNationalHolidaySet::class)->execute($this->holidayPayload(), $actor));
        foreach (['maintenance_national_holiday_years', 'maintenance_national_holiday_sets', 'maintenance_national_holidays'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->postJson(self::HOL, $this->holidayPayload())->assertCreated();
    }
}
