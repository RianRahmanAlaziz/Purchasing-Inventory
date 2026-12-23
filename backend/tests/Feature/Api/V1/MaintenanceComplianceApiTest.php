<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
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

final class MaintenanceComplianceApiTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance/operational-control/compliance';
    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.meters.view', 'maintenance.operational.view'];
    private const DATE = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(self::VIEW);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:01:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(array $permissions = self::VIEW, bool $active = true): User
    {
        $actor = User::factory()->create(['is_active' => $active]);
        $actor->assignRole(Role::findOrCreate('compliance_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function unit(User $actor, bool $enrolled = true, array $days = [1, 2, 3, 4, 5, 6], bool $active = true, ?int $companyId = null): array
    {
        $companyId ??= Company::query()->create(['name' => 'PT Compliance '.Str::random(12)])->id;
        $old = '2026-12-01 00:00:00';
        $asset = DB::table('maintenance_assets')->insertGetId([
            'company_id' => $companyId, 'sequence_number' => (int) DB::table('maintenance_assets')->where('company_id', $companyId)->max('sequence_number') + 1,
            'asset_code' => 'CMP-'.Str::upper(Str::random(16)), 'asset_name' => 'Unit compliance',
            'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual', 'registered_by' => $actor->id,
            'registered_at' => $old, 'is_active' => $active, 'created_at' => $old, 'updated_at' => $old,
        ]);
        $profile = DB::table('maintenance_vehicle_profiles')->insertGetId([
            'asset_id' => $asset, 'meter_mode' => 'odometer_km', 'created_by' => $actor->id,
            'created_at' => $old, 'updated_at' => $old,
        ]);
        $calendar = DB::table('maintenance_operational_calendars')->where('company_id', $companyId)->value('id');
        if ($calendar === null) {
            $calendar = DB::table('maintenance_operational_calendars')->insertGetId(['company_id' => $companyId, 'created_by' => $actor->id, 'created_at' => $old]);
            DB::table('maintenance_operational_calendar_versions')->insert([
                'calendar_id' => $calendar, 'effective_from' => '2026-12-02', 'working_days' => json_encode($days),
                'published_by' => $actor->id, 'published_at' => $old, 'reason' => 'Synthetic test calendar.',
            ]);
        }
        if ($enrolled) {
            DB::table('maintenance_operational_enrollments')->insert([
                'vehicle_profile_id' => $profile, 'calendar_id' => $calendar, 'effective_from' => '2026-12-02',
                'eligible' => true, 'changed_by' => $actor->id, 'reason' => 'Synthetic test enrollment.', 'created_at' => $old,
            ]);
        }

        return ['company' => (int) $companyId, 'asset' => $asset, 'profile' => $profile, 'calendar' => (int) $calendar];
    }

    private function holidays(User $actor, bool $holiday = false): int
    {
        DB::table('maintenance_national_holiday_years')->insertOrIgnore(['year' => 2026]);
        $set = DB::table('maintenance_national_holiday_sets')->insertGetId([
            'year' => 2026, 'effective_from' => '2026-12-02', 'source_reference' => 'Synthetic fixture only',
            'verified_complete' => true, 'published_by' => $actor->id, 'published_at' => '2026-12-01 00:00:00', 'reason' => 'Synthetic fixture.',
        ]);
        if ($holiday) {
            DB::table('maintenance_national_holidays')->insert(['holiday_set_id' => $set, 'holiday_date' => self::DATE, 'name' => 'Synthetic holiday']);
        }

        return $set;
    }

    private function meter(array $unit, User $actor, string $measured, ?string $created, string $type = 'odometer_km'): void
    {
        DB::table('maintenance_meter_readings')->insert([
            'vehicle_profile_id' => $unit['profile'], 'meter_type' => $type, 'reading_value' => '100.000',
            'measured_at' => $measured, 'recorded_by' => $actor->id, 'source' => 'manual',
            'created_at' => $created, 'updated_at' => '2026-12-10 09:00:30',
        ]);
    }

    private function report(array $filters = []): TestResponse
    {
        return $this->getJson(self::BASE.'?'.http_build_query(array_replace(['date' => self::DATE], $filters)));
    }

    private function forUnit(array $unit, array $filters = []): TestResponse
    {
        return $this->report(array_replace(['company_id' => $unit['company']], $filters));
    }

    public function test_guest_cannot_read_compliance(): void
    {
        $this->report()->assertUnauthorized();
    }

    public function test_requires_all_permissions_and_active_account(): void
    {
        foreach (self::VIEW as $permission) {
            $this->signIn(array_values(array_diff(self::VIEW, [$permission])));
            $this->report()->assertForbidden();
        }
        $this->signIn(self::VIEW, false);
        $this->report()->assertForbidden();
    }

    public function test_validation_rejects_future_date_timezone_status_and_pagination(): void
    {
        $this->signIn();
        $this->getJson(self::BASE)->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->report(['date' => '2026-12-11'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->report(['date' => '2026-02-30'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->report(['timezone' => 'UTC', 'obligation_status' => 'recorded', 'per_page' => 101, 'page' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['timezone', 'obligation_status', 'per_page', 'page']);
    }

    public function test_unknown_enrollment_and_holiday_configuration(): void
    {
        $actor = $this->signIn();
        $legacy = $this->unit($actor, false);
        $enrolled = $this->unit($actor);
        $this->forUnit($legacy)->assertOk()->assertJsonPath('data.0.obligation_status', 'unknown')
            ->assertJsonPath('data.0.reason_code', 'enrollment_not_verified');
        $this->forUnit($enrolled)->assertOk()->assertJsonPath('data.0.obligation_status', 'unknown')
            ->assertJsonPath('data.0.reason_code', 'holiday_calendar_not_ready')
            ->assertJsonPath('data.0.manual_follow_up_candidate', false);
    }

    public function test_company_calendar_and_holiday_are_respected(): void
    {
        $actor = $this->signIn();
        $off = $this->unit($actor, true, [1, 2, 3]);
        $working = $this->unit($actor);
        $this->holidays($actor);
        $this->forUnit($off)->assertOk()->assertJsonPath('data.0.reason_code', 'non_working_day')
            ->assertJsonPath('data.0.obligation_status', 'not_required');
        $this->forUnit($working)->assertOk()->assertJsonPath('data.0.obligation_status', 'overdue');
    }

    public function test_holiday_has_independent_recorded_coverage(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $set = $this->holidays($actor, true);
        $this->meter($unit, $actor, '2026-12-10 07:00:00', '2026-12-10 08:00:00');
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'not_required')
            ->assertJsonPath('data.0.coverage_status', 'recorded')->assertJsonPath('data.0.holiday_set_id', $set);
    }

    public function test_cutoff_inclusive_and_original_entry_evidence(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'pending')
            ->assertJsonPath('meta.cutoff_at', '2026-12-10T09:00:00+00:00');
        $this->meter($unit, $actor, '2026-12-10 08:00:00', '2026-12-10 09:00:00');
        $this->meter($unit, $actor, '2026-12-10 08:30:00', '2026-12-10 09:00:01');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:01:00', 'UTC'));
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'on_time')
            ->assertJsonPath('data.0.latest_daily_reading.created_at', '2026-12-10T09:00:01+00:00');
    }

    public function test_late_and_future_or_hourmeter_evidence(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $this->meter($unit, $actor, '2026-12-10 08:00:00', '2026-12-10 08:01:00', 'hourmeter_hours');
        $this->meter($unit, $actor, '2026-12-10 08:30:00', '2026-12-10 09:02:00');
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'overdue');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:03:00', 'UTC'));
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'late');
    }

    public function test_null_original_entry_is_unknown(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $this->meter($unit, $actor, '2026-12-10 08:00:00', null);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'unknown')
            ->assertJsonPath('data.0.coverage_status', 'recorded');
    }

    public function test_historical_roster_uses_effective_enrollment_not_current_active(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor, true, [1, 2, 3, 4, 5, 6], false);
        $this->holidays($actor);
        DB::table('maintenance_operational_enrollments')->insert([
            'vehicle_profile_id' => $unit['profile'], 'calendar_id' => $unit['calendar'], 'effective_from' => '2026-12-10',
            'eligible' => false, 'changed_by' => $actor->id, 'reason' => 'Synthetic closure.', 'created_at' => '2026-12-09 00:00:00',
        ]);
        $this->forUnit($unit, ['date' => '2026-12-09'])->assertOk()->assertJsonPath('data.0.obligation_status', 'overdue');
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'not_required');
    }

    public function test_pending_exemption_does_not_exempt_but_valid_approval_does(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $other = User::factory()->create(['is_active' => true]);
        $id = DB::table('maintenance_vehicle_exemptions')->insertGetId([
            'vehicle_profile_id' => $unit['profile'], 'from_date' => self::DATE, 'to_date' => self::DATE,
            'status' => 'requested', 'reason' => 'Synthetic request.', 'requested_by' => $actor->id, 'requested_at' => '2026-12-10 07:00:00',
        ]);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'overdue');
        DB::table('maintenance_vehicle_exemptions')->where('id', $id)->update([
            'status' => 'approved', 'decided_by' => $other->id, 'decided_at' => '2026-12-10 09:00:00', 'decision_reason' => 'Synthetic approval.',
        ]);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'exempt')
            ->assertJsonPath('data.0.exemption_id', $id);
    }

    public function test_pic_history_and_current_follow_up_recipient_are_distinct(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $other = User::factory()->create(['is_active' => true]);
        foreach ([['2026-12-02', $actor->id], [self::DATE, $other->id]] as [$date, $id]) {
            DB::table('maintenance_vehicle_pic_assignments')->insert([
                'vehicle_profile_id' => $unit['profile'], 'user_id' => $id, 'effective_from' => $date,
                'changed_by' => $actor->id, 'reason' => 'Synthetic assignment.', 'created_at' => '2026-12-01 00:00:00',
            ]);
        }
        $this->forUnit($unit, ['date' => '2026-12-09'])->assertOk()
            ->assertJsonPath('data.0.pic.user_id', $actor->id)->assertJsonPath('data.0.follow_up_pic.user_id', $other->id)
            ->assertJsonPath('data.0.manual_follow_up_candidate', true);
        $other->forceFill(['is_active' => false])->save();
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.follow_up_pic.status', 'unavailable')
            ->assertJsonPath('data.0.manual_follow_up_candidate', false);
    }

    public function test_status_filter_is_applied_before_pagination(): void
    {
        $actor = $this->signIn();
        $first = $this->unit($actor, false);
        $second = $this->unit($actor, true, [1, 2, 3, 4, 5, 6], true, $first['company']);
        $third = $this->unit($actor, true, [1, 2, 3, 4, 5, 6], true, $first['company']);
        $this->holidays($actor);
        $this->forUnit($first, ['obligation_status' => 'overdue', 'per_page' => 1])->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.vehicle_profile_id', $second['profile']);
        $this->forUnit($first, ['obligation_status' => 'overdue', 'per_page' => 1, 'page' => 2])->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.vehicle_profile_id', $third['profile']);
    }

    public function test_historical_calendar_version_not_future_and_preview_unchanged(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        DB::table('maintenance_operational_calendar_versions')->insert([
            'calendar_id' => $unit['calendar'], 'effective_from' => '2026-12-11', 'working_days' => '[1,2,3]',
            'published_by' => $actor->id, 'published_at' => '2026-12-10 00:00:00', 'reason' => 'Future test calendar.',
        ]);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'overdue');
        $this->getJson('/api/v1/maintenance/operational-control?'.http_build_query([
            'date' => self::DATE, 'timezone' => 'Asia/Jakarta', 'company_id' => $unit['company'],
        ]))->assertOk()->assertJsonPath('meta.overdue_policy', 'not_approved');
    }

    public function test_report_calendar_queries_are_reused_across_batches_and_exact_total_preserved(): void
    {
        $actor = $this->signIn();
        $first = $this->unit($actor);
        $last = $first;
        $this->holidays($actor);
        for ($i = 1; $i < 120; $i++) {
            $last = $this->unit($actor, true, [1, 2, 3, 4, 5, 6], true, $first['company']);
        }
        // Measure the service only (no setup, HTTP/auth or fixture SQL).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $page = app(\App\Domain\Maintenance\Queries\ListVehicleCompliance::class)->paginate(
                self::DATE, CarbonImmutable::now('UTC'), $first['company'], 'overdue', 20, 6
            );
            $elapsed = (hrtime(true) - $start) / 1_000_000;
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame(120, $page->total());
        $this->assertCount(20, $page->items());
        $this->assertSame($last['profile'], $page->items()[19]['vehicle_profile_id']);
        foreach (['maintenance_operational_calendar_versions', 'maintenance_national_holiday_sets', 'maintenance_national_holidays'] as $table) {
            $matches = array_filter($queries, static fn (array $q): bool => str_contains(strtolower($q['query']), 'from '.chr(96).$table.chr(96)));
            $this->assertCount(1, $matches, 'Expected a single calendar evidence query for '.$table);
        }
        // A deterministic query budget, not a hardware-dependent latency SLA.
        $this->assertLessThanOrEqual(650, count($queries));
        fwrite(STDERR, sprintf("\nCompliance benchmark: 120 candidates, %d queries, %.2f ms total (%.2f ms SQL)\n",
            count($queries), $elapsed, array_sum(array_column($queries, 'time'))));
    }

    public function test_report_cache_does_not_leak_across_companies_or_requests(): void
    {
        $actor = $this->signIn();
        $working = $this->unit($actor);
        $off = $this->unit($actor, true, [1, 2, 3]);
        $this->holidays($actor);
        $service = app(\App\Domain\Maintenance\Queries\ListVehicleCompliance::class);
        $asOf = CarbonImmutable::now('UTC');
        $first = $service->paginate(self::DATE, $asOf, $working['company'], null, 15, 1);
        $second = $service->paginate(self::DATE, $asOf, $off['company'], null, 15, 1);
        $this->assertSame('overdue', $first->items()[0]['obligation_status']);
        $this->assertSame('not_required', $second->items()[0]['obligation_status']);
        DB::table('maintenance_national_holidays')->insert([
            'holiday_set_id' => DB::table('maintenance_national_holiday_sets')->where('year', 2026)->where('effective_from', '2026-12-02')->value('id'),
            'holiday_date' => self::DATE, 'name' => 'Synthetic changed fixture.',
        ]);
        $third = $service->paginate(self::DATE, $asOf, $working['company'], null, 15, 1);
        $this->assertSame('not_required', $third->items()[0]['obligation_status']);
        $this->assertSame('national_holiday', $third->items()[0]['reason_code']);
    }
}
