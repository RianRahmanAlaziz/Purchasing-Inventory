<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SaveMaintenanceVehicleProfile;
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

final class MaintenanceVehicleOperationalHistoryApiTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance/vehicle-profiles';
    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.operational.view'];
    private const MANAGE = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies'];
    private const ENROLL = 'maintenance.operational.manage-enrollment';
    private const PIC = 'maintenance.operational.manage-pic';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(array_merge(self::VIEW, self::MANAGE, [self::ENROLL, self::PIC]));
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
        $actor->assignRole(Role::findOrCreate('operational_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? array_merge(self::VIEW, self::MANAGE, [self::ENROLL, self::PIC]));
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

    private function enrollmentUrl(MaintenanceVehicleProfile $profile): string
    {
        return self::BASE.'/'.$profile->id.'/operational-enrollments';
    }

    private function picUrl(MaintenanceVehicleProfile $profile): string
    {
        return self::BASE.'/'.$profile->id.'/pic-assignments';
    }

    private function enrollmentPayload(MaintenanceOperationalCalendar $calendar, array $changes = []): array
    {
        return array_replace(['calendar_id' => $calendar->id, 'effective_from' => '2026-12-11',
            'eligible' => true, 'reason' => 'Verifikasi kewajiban kendaraan oleh GA.'], $changes);
    }

    private function picPayload(?int $id, array $changes = []): array
    {
        return array_replace(['user_id' => $id, 'effective_from' => '2026-12-11',
            'reason' => 'Penugasan PIC pencatatan kilometer.'], $changes);
    }

    public function test_guests_are_unauthorized(): void
    {
        $profile = $this->legacy(User::factory()->create());
        foreach ([$this->enrollmentUrl($profile), $this->picUrl($profile)] as $url) {
            $this->getJson($url)->assertUnauthorized();
            $this->postJson($url, [])->assertUnauthorized();
        }
    }

    public function test_permissions_require_existing_vehicle_scope_and_action_permission(): void
    {
        $profile = $this->legacy($this->signIn());
        $calendar = $this->calendar($profile->asset);
        foreach (self::VIEW as $missing) {
            $this->signIn(array_values(array_diff(self::VIEW, [$missing])));
            $this->getJson($this->enrollmentUrl($profile))->assertForbidden();
            $this->getJson($this->picUrl($profile))->assertForbidden();
        }
        foreach (array_merge(self::MANAGE, [self::ENROLL]) as $missing) {
            $this->signIn(array_values(array_diff(array_merge(self::MANAGE, [self::ENROLL]), [$missing])));
            $this->postJson($this->enrollmentUrl($profile), $this->enrollmentPayload($calendar))->assertForbidden();
        }
        foreach (array_merge(self::MANAGE, [self::PIC]) as $missing) {
            $this->signIn(array_values(array_diff(array_merge(self::MANAGE, [self::PIC]), [$missing])));
            $this->postJson($this->picUrl($profile), $this->picPayload($profile->created_by))->assertForbidden();
        }
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 0);
    }

    public function test_legacy_enrollment_is_prospective_and_history_is_resolved_by_date(): void
    {
        $actor = $this->signIn();
        $profile = $this->legacy($actor);
        $calendar = $this->calendar($profile->asset);
        $url = $this->enrollmentUrl($profile);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.effective.status', 'unknown');
        $id = $this->postJson($url, $this->enrollmentPayload($calendar))->assertCreated()
            ->assertJsonPath('data.changed_by', $actor->id)->json('data.id');
        $this->getJson($url.'?date=2026-12-10')->assertOk()->assertJsonPath('meta.effective.status', 'unknown');
        $this->getJson($url.'?date=2026-12-11')->assertOk()->assertJsonPath('meta.effective.enrollment_id', $id)
            ->assertJsonPath('meta.effective.eligible', true);
        $this->postJson($url, $this->enrollmentPayload($calendar, ['effective_from' => '2026-12-12']))->assertStatus(409);
        $this->assertDatabaseCount('maintenance_operational_enrollments', 1);
    }

    public function test_enrollment_rejects_foreign_calendar_backdating_and_spoofing(): void
    {
        $actor = $this->signIn();
        $profile = $this->legacy($actor);
        $calendar = $this->calendar($profile->asset);
        $other = $this->calendar($this->asset($actor));
        $url = $this->enrollmentUrl($profile);
        $this->postJson($url, $this->enrollmentPayload($other))->assertUnprocessable()->assertJsonValidationErrors('calendar_id');
        $this->postJson($url, $this->enrollmentPayload($calendar, ['effective_from' => '2026-12-10']))->assertStatus(409);
        $this->postJson($url, $this->enrollmentPayload($calendar, ['changed_by' => 999]))->assertUnprocessable();
        $this->postJson($url, $this->enrollmentPayload($calendar, ['eligible' => false]))->assertStatus(409);
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
    }

    public function test_heavy_equipment_hourmeter_only_and_inactive_cannot_enroll_as_eligible(): void
    {
        $actor = $this->signIn();
        foreach ([$this->legacy($actor, 'heavy_equipment'), $this->legacy($actor, mode: 'hourmeter_hours'),
            $this->legacy($actor, active: false)] as $profile) {
            $calendar = $this->calendar($profile->asset);
            $this->postJson($this->enrollmentUrl($profile), $this->enrollmentPayload($calendar))->assertStatus(409);
        }
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
    }

    public function test_inactive_history_can_be_closed_prospectively_without_erasing_prior_obligation(): void
    {
        $profile = $this->legacy($this->signIn());
        $calendar = $this->calendar($profile->asset);
        $url = $this->enrollmentUrl($profile);
        $this->postJson($url, $this->enrollmentPayload($calendar))->assertCreated();
        // Simulate lifecycle change; no public active/deactivate API exists yet.
        $asset = $profile->asset;
        $asset->is_active = false;
        $asset->save();
        $this->postJson($url, $this->enrollmentPayload($calendar, ['effective_from' => '2026-12-12', 'eligible' => false]))->assertCreated();
        $this->getJson($url.'?date=2026-12-11')->assertOk()->assertJsonPath('meta.effective.eligible', true);
        $this->getJson($url.'?date=2026-12-12')->assertOk()->assertJsonPath('meta.effective.eligible', false);
    }

    public function test_new_eligible_profile_initializes_tomorrow_in_same_profile_transaction(): void
    {
        $actor = $this->signIn(self::MANAGE);
        $asset = $this->asset($actor);
        $calendar = $this->calendar($asset);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 17:00:00', 'UTC')); // Dec 11 WIB.
        $id = $this->postJson(self::BASE, ['asset_id' => $asset->id, 'meter_mode' => 'both',
            'reason' => 'Registrasi profil kendaraan operasional.'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('maintenance_operational_enrollments', [
            'vehicle_profile_id' => $id, 'calendar_id' => $calendar->id,
            'effective_from' => '2026-12-12', 'eligible' => true, 'changed_by' => $actor->id,
        ]);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 0);
    }

    public function test_profile_creation_without_calendar_or_without_odometer_does_not_guess_enrollment(): void
    {
        $actor = $this->signIn();
        $asset = $this->asset($actor);
        $heavy = $this->asset($actor, 'heavy_equipment');
        $this->calendar($heavy);
        $hour = $this->asset($actor);
        $this->calendar($hour);
        foreach ([[$asset, 'odometer_km'], [$heavy, 'both'], [$hour, 'hourmeter_hours']] as [$unit, $mode]) {
            $this->postJson(self::BASE, ['asset_id' => $unit->id, 'meter_mode' => $mode,
                'reason' => 'Registrasi profil kendaraan operasional.'])->assertCreated();
        }
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
    }

    public function test_mode_transition_initializes_and_cannot_remove_enrolled_odometer(): void
    {
        $profile = $this->legacy($this->signIn(), mode: 'hourmeter_hours');
        $this->calendar($profile->asset);
        $url = self::BASE.'/'.$profile->id;
        $this->patchJson($url, ['meter_mode' => 'both', 'reason' => 'Aktivasi odometer kendaraan.'])->assertOk();
        $this->assertDatabaseCount('maintenance_operational_enrollments', 1);
        $this->patchJson($url, ['meter_mode' => 'hourmeter_hours', 'reason' => 'Perubahan mode menjadi jam kerja.'])->assertStatus(409);
        $this->assertSame('both', $profile->fresh()->meter_mode);
    }

    public function test_pic_versions_unassignment_and_pagination_do_not_grant_permissions(): void
    {
        $actor = $this->signIn();
        $profile = $this->legacy($actor);
        $a = User::factory()->create(['is_active' => true]);
        $b = User::factory()->create(['is_active' => true]);
        $url = $this->picUrl($profile);
        $this->postJson($url, $this->picPayload($a->id))->assertCreated()->assertJsonPath('data.changed_by', $actor->id);
        $this->postJson($url, $this->picPayload($b->id, ['effective_from' => '2026-12-12']))->assertCreated();
        $this->postJson($url, $this->picPayload(null, ['effective_from' => '2026-12-13']))->assertCreated();
        $this->getJson($url.'?date=2026-12-11&per_page=1')->assertOk()->assertJsonPath('meta.effective.user_id', $a->id)
            ->assertJsonPath('meta.pagination.total', 3)->assertJsonPath('data.0.user_id', null);
        $this->getJson($url.'?date=2026-12-12')->assertOk()->assertJsonPath('meta.effective.user_id', $b->id);
        $this->getJson($url.'?date=2026-12-13')->assertOk()->assertJsonPath('meta.effective.status', 'unassigned');
        $this->assertCount(0, $a->fresh()->roles);
        $this->assertCount(0, $a->fresh()->permissions);
    }

    public function test_pic_rejects_inactive_missing_duplicate_and_retroactive_or_spoofed_input(): void
    {
        $profile = $this->legacy($this->signIn());
        $active = User::factory()->create(['is_active' => true]);
        $inactive = User::factory()->create(['is_active' => false]);
        $url = $this->picUrl($profile);
        $this->postJson($url, $this->picPayload($inactive->id))->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($url, $this->picPayload($active->id + 1000000))->assertUnprocessable();
        $this->postJson($url, $this->picPayload($active->id, ['effective_from' => '2026-12-10']))->assertStatus(409);
        $this->postJson($url, $this->picPayload($active->id, ['created_at' => '2026-01-01']))->assertUnprocessable();
        $this->postJson($url, $this->picPayload($active->id))->assertCreated();
        $this->postJson($url, $this->picPayload($active->id, ['effective_from' => '2026-12-12']))->assertStatus(409);
        $this->postJson($url, $this->picPayload(null))->assertStatus(409);
        $this->patchJson($url, [])->assertStatus(405);
        $this->deleteJson($url)->assertStatus(405);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 1);
    }

    public function test_pic_deactivation_is_flagged_without_rewriting_assignment(): void
    {
        $profile = $this->legacy($this->signIn());
        $pic = User::factory()->create(['is_active' => true]);
        $url = $this->picUrl($profile);
        $id = $this->postJson($url, $this->picPayload($pic->id))->assertCreated()->json('data.id');
        $pic->is_active = false;
        $pic->save();
        $this->getJson($url.'?date=2026-12-11')->assertOk()->assertJsonPath('meta.effective.status', 'unavailable')
            ->assertJsonPath('meta.effective.assignment_id', $id)->assertJsonPath('meta.effective.user_id', $pic->id);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 1);
    }

    public function test_new_profile_and_audit_roll_back_when_auto_enrollment_fails(): void
    {
        $actor = $this->signIn();
        $asset = $this->asset($actor);
        $this->calendar($asset);
        $original = MaintenanceOperationalEnrollment::getEventDispatcher();
        $this->assertNotNull($original);
        MaintenanceOperationalEnrollment::setEventDispatcher(clone $original);
        MaintenanceOperationalEnrollment::creating(static function (): void {
            throw new \RuntimeException('Injected enrollment failure');
        });
        try {
            app(SaveMaintenanceVehicleProfile::class)->create(['asset_id' => $asset->id, 'meter_mode' => 'odometer_km',
                'reason' => 'Registrasi profil kendaraan operasional.'], $actor);
            $this->fail('Expected enrollment failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected enrollment failure', $exception->getMessage());
        } finally {
            MaintenanceOperationalEnrollment::setEventDispatcher($original);
        }
        $this->assertDatabaseCount('maintenance_vehicle_profiles', 0);
        $this->assertDatabaseCount('maintenance_vehicle_profile_events', 0);
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
    }

    public function test_history_operations_do_not_mutate_inventory_or_meter_records(): void
    {
        $profile = $this->legacy($this->signIn());
        $calendar = $this->calendar($profile->asset);
        $tables = ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances',
            'maintenance_meter_readings', 'maintenance_meter_reading_events'];
        $before = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $this->postJson($this->enrollmentUrl($profile), $this->enrollmentPayload($calendar))->assertCreated();
        $this->postJson($this->picUrl($profile), $this->picPayload($profile->created_by))->assertCreated();
        $this->getJson($this->enrollmentUrl($profile))->assertOk();
        $this->getJson($this->picUrl($profile))->assertOk();
        $this->assertSame($before, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }
}
