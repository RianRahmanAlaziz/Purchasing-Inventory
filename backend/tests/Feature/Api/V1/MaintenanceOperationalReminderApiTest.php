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

final class MaintenanceOperationalReminderApiTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance/operational-control/compliance';
    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.meters.view', 'maintenance.operational.view'];
    private const EXTRA = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.reminders.view', 'maintenance.reminders.record'];
    private const DATE = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(array_merge(self::VIEW, self::EXTRA));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:01:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(?array $permissions = null, bool $active = true): User
    {
        $actor = User::factory()->create(['is_active' => $active]);
        $actor->assignRole(Role::findOrCreate('compliance_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? array_merge(self::VIEW, self::EXTRA));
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

    private function assign(array $unit, User $actor, User $pic, string $date = '2026-12-02'): int
    {
        return DB::table('maintenance_vehicle_pic_assignments')->insertGetId([
            'vehicle_profile_id' => $unit['profile'], 'user_id' => $pic->id,
            'effective_from' => $date, 'changed_by' => $actor->id,
            'reason' => 'Synthetic assignment.', 'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function ready(User $actor): array
    {
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $pic = User::factory()->create(['is_active' => true]);
        $unit['assignment'] = $this->assign($unit, $actor, $pic);
        $unit['pic'] = $pic;
        return $unit;
    }

    private function url(array $unit): string
    {
        return '/api/v1/maintenance/vehicle-profiles/'.$unit['profile'].'/operational-reminders';
    }

    private function payload(array $unit, array $changes = []): array
    {
        return array_replace([
            'obligation_date' => self::DATE, 'recipient_user_id' => $unit['pic']->id,
            'channel' => 'phone', 'note' => 'PIC dihubungi secara manual.', 'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    public function test_guest_denied(): void
    {
        $this->getJson('/api/v1/maintenance/vehicle-profiles/1/operational-reminders')->assertUnauthorized();
        $this->postJson('/api/v1/maintenance/vehicle-profiles/1/operational-reminders')->assertUnauthorized();
    }

    public function test_requires_distinct_read_write_permissions_and_global_scope(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $all = array_merge(self::VIEW, self::EXTRA);
        foreach (array_merge(self::VIEW, ['maintenance.reminders.view']) as $missing) {
            $this->signIn(array_values(array_diff($all, [$missing])));
            $this->getJson($this->url($unit))->assertForbidden();
        }
        foreach (array_merge(self::VIEW, ['maintenance.reminders.record', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies']) as $missing) {
            $this->signIn(array_values(array_diff($all, [$missing])));
            $this->postJson($this->url($unit), $this->payload($unit))->assertForbidden();
        }
        $this->signIn($all, false);
        $this->postJson($this->url($unit), $this->payload($unit))->assertForbidden();
    }

    public function test_records_manual_action_and_counts_without_dispatch(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Mail::fake();
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $tables = ['stock_movements', 'inventory_balances', 'maintenance_meter_readings', 'maintenance_vehicle_exemptions'];
        $before = array_map(fn ($table) => DB::table($table)->count(), $tables);
        $response = $this->postJson($this->url($unit), $this->payload($unit))->assertCreated()
            ->assertJsonPath('data.actor_id', $actor->id)
            ->assertJsonPath('data.recipient_user_id', $unit['pic']->id)
            ->assertJsonPath('data.pic_assignment_id', $unit['assignment'])
            ->assertJsonPath('data.reminded_at', '2026-12-10T09:01:00+00:00')
            ->assertJsonPath('meta.replayed', false)
            ->assertJsonMissingPath('data.fingerprint')->assertJsonMissingPath('data.idempotency_key');
        $this->assertDatabaseHas('maintenance_operational_reminders', ['id' => $response->json('data.id')]);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.reminder_count', 1)
            ->assertJsonPath('data.0.obligation_status', 'overdue');
        $this->assertSame($before, array_map(fn ($table) => DB::table($table)->count(), $tables));
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    public function test_payload_validation_and_server_owned_fields(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $this->postJson($this->url($unit), $this->payload($unit, [
            'channel' => ' ', 'note' => '', 'idempotency_key' => 'bad', 'actor_id' => $actor->id,
            'reminded_at' => '2026-12-10 00:00:00', 'calendar_version_id' => 1,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['channel', 'note', 'idempotency_key', 'actor_id', 'reminded_at', 'calendar_version_id']);
        $this->postJson($this->url($unit), $this->payload($unit, ['obligation_date' => '2026-12-11']))
            ->assertUnprocessable()->assertJsonValidationErrors('obligation_date');
        $this->assertDatabaseCount('maintenance_operational_reminders', 0);
    }

    public function test_exact_cutoff_and_late_reading_block_new_reminder(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:01:00', 'UTC'));
        $this->meter($unit, $actor, '2026-12-10 08:00:00', '2026-12-10 09:00:01');
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $this->assertDatabaseCount('maintenance_operational_reminders', 0);
    }

    public function test_unknown_and_nonworking_date_block_reminders(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor, false);
        $pic = User::factory()->create(['is_active' => true]);
        $unit['pic'] = $pic;
        $this->assign($unit, $actor, $pic);
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $off = $this->unit($actor, true, [1,2,3]);
        $off['pic'] = $pic;
        $this->assign($off, $actor, $pic);
        $this->holidays($actor);
        $this->postJson($this->url($off), $this->payload($off))->assertConflict();
    }

    public function test_approved_exemption_blocks_reminder(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        DB::table('maintenance_vehicle_exemptions')->insert([
            'vehicle_profile_id' => $unit['profile'], 'from_date' => self::DATE, 'to_date' => self::DATE,
            'status' => 'approved', 'reason' => 'Synthetic exemption.', 'requested_by' => $actor->id,
            'requested_at' => '2026-12-10 07:00:00', 'decided_by' => $unit['pic']->id,
            'decided_at' => '2026-12-10 08:00:00', 'decision_reason' => 'Synthetic decision.',
        ]);
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
    }

    public function test_missing_inactive_and_stale_recipient_are_rejected(): void
    {
        $actor = $this->signIn();
        $unit = $this->unit($actor);
        $this->holidays($actor);
        $unit['pic'] = User::factory()->create(['is_active' => true]);
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $this->assign($unit, $actor, $unit['pic']);
        $unit['pic']->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $next = User::factory()->create(['is_active' => true]);
        $this->assign($unit, $actor, $next, self::DATE);
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $this->postJson($this->url($unit), $this->payload($unit, ['recipient_user_id' => $next->id]))->assertCreated();
    }

    public function test_same_key_replay_after_resolution_and_distinct_key_conflicts(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $data = $this->payload($unit);
        $id = $this->postJson($this->url($unit), $data)->assertCreated()->json('data.id');
        $this->meter($unit, $actor, '2026-12-10 08:00:00', '2026-12-10 09:00:01');
        $this->postJson($this->url($unit), $data)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('meta.replayed', true);
        $this->postJson($this->url($unit), $this->payload($unit))->assertConflict();
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.obligation_status', 'late')->assertJsonPath('data.0.reminder_count', 1);
        $this->assertDatabaseCount('maintenance_operational_reminders', 1);
    }

    public function test_same_key_changed_payload_actor_or_profile_conflicts(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $data = $this->payload($unit);
        $this->postJson($this->url($unit), $data)->assertCreated();
        $this->postJson($this->url($unit), array_replace($data, ['note' => 'Different action']))->assertConflict();
        $other = $this->unit($actor);
        $this->postJson($this->url($other), $data)->assertConflict();
        $this->signIn();
        $this->postJson($this->url($unit), $data)->assertConflict();
        $this->assertDatabaseCount('maintenance_operational_reminders', 1);
    }

    public function test_distinct_actions_and_date_filtered_history_pagination(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $first = $this->postJson($this->url($unit), $this->payload($unit))->assertCreated()->json('data.id');
        $second = $this->postJson($this->url($unit), $this->payload($unit))->assertCreated()->json('data.id');
        $this->postJson($this->url($unit), $this->payload($unit, ['obligation_date' => '2026-12-09']))->assertCreated();
        $this->getJson($this->url($unit).'?date='.self::DATE.'&per_page=1')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.id', $second);
        $this->getJson($this->url($unit).'?date='.self::DATE.'&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $first);
        $this->forUnit($unit)->assertOk()->assertJsonPath('data.0.reminder_count', 2);
    }

    public function test_historical_obligation_uses_current_pic_and_preserves_prior_snapshot(): void
    {
        $actor = $this->signIn();
        $unit = $this->ready($actor);
        $id = $this->postJson($this->url($unit), $this->payload($unit, ['obligation_date' => '2026-12-09']))->assertCreated()->json('data.id');
        $next = User::factory()->create(['is_active' => true]);
        $assignment = $this->assign($unit, $actor, $next, self::DATE);
        $this->postJson($this->url($unit), $this->payload($unit, ['obligation_date' => '2026-12-09', 'recipient_user_id' => $next->id]))
            ->assertCreated()->assertJsonPath('data.pic_assignment_id', $assignment);
        $this->assertDatabaseHas('maintenance_operational_reminders', ['id' => $id, 'recipient_user_id' => $unit['pic']->id, 'pic_assignment_id' => $unit['assignment']]);
    }
}
