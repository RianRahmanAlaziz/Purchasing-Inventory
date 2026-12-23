<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SaveVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemptionEvent;
use App\Domain\Maintenance\Queries\ResolveVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalEnrollment;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceVehicleExemptionApiTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance/vehicle-exemptions';
    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.exemptions.view'];
    private const MANAGE = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies'];
    private const REQUEST = 'maintenance.exemptions.request';
    private const DECIDE = 'maintenance.exemptions.decide';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(array_merge(self::VIEW, self::MANAGE, [self::REQUEST, self::DECIDE]));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'));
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
        $actor->assignRole(Role::findOrCreate('operational_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? array_merge(self::VIEW, self::MANAGE, [self::REQUEST, self::DECIDE]));
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function asset(User $actor, string $type = 'vehicle', bool $active = true): MaintenanceAsset
    {
        $company = Company::query()->create(['name' => 'PT Ops '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'OP-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji';
        $asset->asset_type = $type;
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = $active;
        $asset->save();

        return $asset;
    }

    private function calendar(MaintenanceAsset $asset): MaintenanceOperationalCalendar
    {
        // Calendar parent only, intentionally no holiday or published version.
        $calendar = new MaintenanceOperationalCalendar();
        $calendar->company_id = $asset->company_id;
        $calendar->created_by = $asset->registered_by;
        $calendar->created_at = now();
        $calendar->save();

        return $calendar;
    }

    private function legacy(User $actor, string $type = 'vehicle', string $mode = 'odometer_km', bool $active = true): MaintenanceVehicleProfile
    {
        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $this->asset($actor, $type, $active)->id;
        $profile->meter_mode = $mode;
        $profile->created_by = $actor->id;
        $profile->save();

        return $profile;
    }

    private function enrolled(User $actor): MaintenanceVehicleProfile
    {
        $profile = $this->legacy($actor);
        $calendar = $this->calendar($profile->asset);
        $row = new MaintenanceOperationalEnrollment();
        $row->vehicle_profile_id = $profile->id;
        $row->calendar_id = $calendar->id;
        $row->effective_from = '2026-12-10';
        $row->eligible = true;
        $row->changed_by = $actor->id;
        $row->reason = 'Fixture enrollment verified.';
        $row->created_at = now()->subDay();
        $row->save();

        return $profile;
    }

    private function payload(MaintenanceVehicleProfile $profile, array $changes = []): array
    {
        return array_replace(['vehicle_profile_id' => $profile->id, 'from_date' => '2026-12-10',
            'to_date' => '2026-12-12', 'reason' => 'Kendaraan sedang servis di bengkel.'], $changes);
    }

    private function submit(MaintenanceVehicleProfile $profile, array $changes = []): int
    {
        return (int) $this->postJson(self::BASE, $this->payload($profile, $changes))->assertCreated()->json('data.id');
    }

    private function decision(int $id, string $action = 'approve'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::BASE.'/'.$id.'/'.$action, ['reason' => 'Hasil pemeriksaan petugas berwenang.']);
    }

    private function resolve(MaintenanceVehicleProfile $profile, string $date, string $at = '2026-12-10 09:00:00'): ?MaintenanceVehicleExemption
    {
        return app(ResolveVehicleExemption::class)->resolve($profile, $date, CarbonImmutable::parse($at, 'UTC'));
    }

    public function test_guest_cannot_access_routes(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->postJson(self::BASE, [])->assertUnauthorized();
    }

    public function test_permissions_and_global_scope_are_required_for_each_action(): void
    {
        $profile = $this->enrolled($this->signIn());
        $id = $this->submit($profile);
        foreach (self::VIEW as $missing) {
            $this->signIn(array_values(array_diff(self::VIEW, [$missing])));
            $this->getJson(self::BASE)->assertForbidden();
            $this->getJson(self::BASE.'/'.$id)->assertForbidden();
        }
        foreach (array_merge(self::MANAGE, [self::REQUEST]) as $missing) {
            $this->signIn(array_values(array_diff(array_merge(self::MANAGE, [self::REQUEST]), [$missing])));
            $this->postJson(self::BASE, $this->payload($profile))->assertForbidden();
        }
        foreach (array_merge(self::MANAGE, [self::DECIDE]) as $missing) {
            $this->signIn(array_values(array_diff(array_merge(self::MANAGE, [self::DECIDE]), [$missing])));
            $this->decision($id)->assertForbidden();
            $this->decision($id, 'reject')->assertForbidden();
        }
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 1);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 1);
    }

    public function test_request_has_server_owned_state_and_pending_does_not_exempt(): void
    {
        $actor = $this->signIn();
        $profile = $this->enrolled($actor);
        $id = $this->postJson(self::BASE, $this->payload($profile))->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.requested_by', $actor->id)
            ->assertJsonPath('data.decided_by', null)
            ->assertJsonPath('data.events.0.before_payload', null)
            ->assertJsonPath('data.events.0.after_payload.status', 'requested')->json('data.id');
        $this->assertNull($this->resolve($profile, '2026-12-10'));
        $this->getJson(self::BASE.'/'.$id)->assertOk()->assertJsonCount(1, 'data.events');
    }

    public function test_invalid_dates_reason_and_spoofed_fields_are_rejected(): void
    {
        $profile = $this->enrolled($this->signIn());
        foreach ([
            ['from_date' => '2026-02-30'], ['to_date' => '2026-12-09'],
            ['reason' => 'short'], ['status' => 'approved'], ['requested_by' => 999],
            ['decided_at' => '2026-12-10 08:00:00'],
        ] as $change) {
            $this->postJson(self::BASE, $this->payload($profile, $change))->assertUnprocessable();
        }
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 0);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 0);
    }

    public function test_missing_enrollment_and_ineligible_vehicle_are_rejected(): void
    {
        $actor = $this->signIn();
        foreach ([$this->legacy($actor), $this->legacy($actor, 'heavy_equipment'),
            $this->legacy($actor, mode: 'hourmeter_hours'), $this->legacy($actor, active: false)] as $profile) {
            $this->postJson(self::BASE, $this->payload($profile))->assertStatus(409);
        }
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 0);
    }

    public function test_entire_interval_must_be_eligible(): void
    {
        $profile = $this->enrolled($this->signIn());
        $start = $profile->operationalEnrollments()->firstOrFail();
        $row = $start->replicate();
        $row->effective_from = '2026-12-12';
        $row->eligible = false;
        $row->save();
        $this->postJson(self::BASE, $this->payload($profile))->assertStatus(409);
        $this->submit($profile, ['to_date' => '2026-12-11']);
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 1);
    }

    public function test_request_cannot_be_backdated_or_created_after_start_cutoff(): void
    {
        $profile = $this->enrolled($this->signIn());
        $this->postJson(self::BASE, $this->payload($profile, ['from_date' => '2026-12-09']))->assertStatus(409);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:01', 'UTC'));
        $this->postJson(self::BASE, $this->payload($profile))->assertStatus(409);
        $this->submit($profile, ['from_date' => '2026-12-11']);
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 1);
    }

    public function test_self_decision_is_forbidden_even_with_both_permissions(): void
    {
        $profile = $this->enrolled($this->signIn());
        $id = $this->submit($profile);
        $this->decision($id)->assertForbidden();
        $this->decision($id, 'reject')->assertForbidden();
        $this->assertDatabaseHas('maintenance_vehicle_exemptions', ['id' => $id, 'status' => 'requested']);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 1);
    }

    public function test_approval_at_inclusive_cutoff_preserves_audit_and_resolves_only_inside_range(): void
    {
        $requester = $this->signIn();
        $profile = $this->enrolled($requester);
        $id = $this->submit($profile);
        $decider = $this->signIn(array_merge(self::MANAGE, [self::DECIDE]));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));
        $this->decision($id)->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', $decider->id)
            ->assertJsonPath('data.requested_by', $requester->id)
            ->assertJsonPath('data.events.1.before_payload.status', 'requested')
            ->assertJsonPath('data.events.1.after_payload.status', 'approved')
            ->assertJsonCount(2, 'data.events');
        $this->assertNull($this->resolve($profile, '2026-12-10', '2026-12-10 08:59:59'));
        $this->assertSame($id, $this->resolve($profile, '2026-12-10')->id);
        $this->assertSame($id, $this->resolve($profile, '2026-12-12')->id);
        $this->assertNull($this->resolve($profile, '2026-12-13'));
        $this->assertNull($this->resolve($profile, '2026-12-09'));
    }

    public function test_late_approval_is_rejected_but_late_rejection_can_close_request(): void
    {
        $profile = $this->enrolled($this->signIn());
        $id = $this->submit($profile);
        $this->signIn();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:01', 'UTC'));
        $this->decision($id)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 1);
        $this->decision($id, 'reject')->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertNull($this->resolve($profile, '2026-12-10', '2026-12-10 10:00:00'));
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 2);
    }

    public function test_approved_overlap_inclusive_is_blocked_and_adjacent_period_is_allowed(): void
    {
        $requester = $this->signIn();
        $profile = $this->enrolled($requester);
        $first = $this->submit($profile);
        $second = $this->submit($profile, ['from_date' => '2026-12-12', 'to_date' => '2026-12-14']);
        $third = $this->submit($profile, ['from_date' => '2026-12-13', 'to_date' => '2026-12-14']);
        $this->signIn();
        $this->decision($first)->assertOk();
        $this->decision($second)->assertStatus(409);
        $this->decision($third)->assertOk();
        $this->postJson(self::BASE, $this->payload($profile))->assertStatus(409);
        $this->assertDatabaseHas('maintenance_vehicle_exemptions', ['id' => $second, 'status' => 'requested']);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 5);
    }

    public function test_approval_rechecks_enrollment_and_asset_state(): void
    {
        $profile = $this->enrolled($this->signIn());
        $id = $this->submit($profile);
        $asset = $profile->asset;
        $asset->is_active = false;
        $asset->save();
        $this->signIn();
        $this->decision($id)->assertStatus(409);
        $asset->is_active = true;
        $asset->save();
        $row = $profile->operationalEnrollments()->firstOrFail()->replicate();
        $row->effective_from = '2026-12-11';
        $row->eligible = false;
        $row->save();
        $this->decision($id)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 1);
    }

    public function test_terminal_decisions_and_mutation_routes_cannot_overwrite_history(): void
    {
        $profile = $this->enrolled($this->signIn());
        $id = $this->submit($profile);
        $this->signIn();
        $this->postJson(self::BASE.'/'.$id.'/approve', ['reason' => 'Valid decision reason.', 'decided_by' => 999])->assertUnprocessable();
        $this->decision($id)->assertOk();
        $this->decision($id)->assertStatus(409);
        $this->decision($id, 'reject')->assertStatus(409);
        $this->patchJson(self::BASE.'/'.$id, [])->assertStatus(405);
        $this->deleteJson(self::BASE.'/'.$id)->assertStatus(405);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 2);
    }

    public function test_list_filters_before_pagination_and_detail_contains_audit(): void
    {
        $actor = $this->signIn();
        $a = $this->enrolled($actor);
        $b = $this->enrolled($actor);
        $first = $this->submit($a);
        $this->submit($b);
        $this->submit($a, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15']);
        $this->signIn();
        $this->decision($first)->assertOk();
        $this->getJson(self::BASE.'?company_id='.$a->asset->company_id.'&date=2026-12-12&status=approved&per_page=1')
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $first);
        $this->getJson(self::BASE.'?vehicle_profile_id='.$a->id.'&status=requested')
            ->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson(self::BASE.'/'.$first)->assertOk()->assertJsonCount(2, 'data.events');
    }

    private function failAudit(callable $operation): void
    {
        $original = MaintenanceVehicleExemptionEvent::getEventDispatcher();
        $this->assertNotNull($original);
        MaintenanceVehicleExemptionEvent::setEventDispatcher(clone $original);
        MaintenanceVehicleExemptionEvent::creating(static function (): void {
            throw new \RuntimeException('Injected exemption audit failure');
        });
        try {
            $operation();
            $this->fail('Expected audit failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected exemption audit failure', $exception->getMessage());
        } finally {
            MaintenanceVehicleExemptionEvent::setEventDispatcher($original);
        }
    }

    public function test_request_and_decision_roll_back_on_audit_failure(): void
    {
        $actor = $this->signIn();
        $profile = $this->enrolled($actor);
        $action = app(SaveVehicleExemption::class);
        $this->failAudit(fn () => $action->request($this->payload($profile), $actor));
        $this->assertDatabaseCount('maintenance_vehicle_exemptions', 0);
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 0);
        $id = $this->submit($profile);
        $decider = $this->signIn();
        $before = DB::table('maintenance_vehicle_exemptions')->where('id', $id)->sole();
        $this->failAudit(fn () => $action->decide($id, true, ['reason' => 'Valid approval reason.'], $decider));
        $this->assertEquals($before, DB::table('maintenance_vehicle_exemptions')->where('id', $id)->sole());
        $this->assertDatabaseCount('maintenance_vehicle_exemption_events', 1);
        $this->decision($id)->assertOk();
    }

    public function test_exemption_workflow_does_not_mutate_meter_inventory_or_enrollment(): void
    {
        $profile = $this->enrolled($this->signIn());
        $tables = ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances',
            'maintenance_meter_readings', 'maintenance_meter_reading_events',
            'maintenance_operational_enrollments', 'maintenance_vehicle_pic_assignments'];
        $before = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $id = $this->submit($profile);
        $this->signIn();
        $this->decision($id)->assertOk();
        $this->getJson(self::BASE.'/'.$id)->assertOk();
        $this->assertSame($before, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }
}
