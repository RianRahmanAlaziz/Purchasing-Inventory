<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SaveMaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceMeterReadingEvent;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceMeterReadingApiTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.meters.view'];
    private const RECORD = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.record'];
    private const CORRECT = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.correct'];
    private const BASE = '/api/v1/maintenance/vehicle-profiles/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(array_unique(array_merge(self::VIEW, self::RECORD, self::CORRECT)));
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(?array $permissions = null): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('meter_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? array_unique(array_merge(self::VIEW, self::RECORD, self::CORRECT)));
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function profile(User $actor, string $mode = 'both', bool $active = true): MaintenanceVehicleProfile
    {
        $company = Company::query()->create(['name' => 'PT Meter '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'METER-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji';
        $asset->asset_type = 'heavy_equipment';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = $active;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = $mode;
        $profile->created_by = $actor->id;
        $profile->save();

        return $profile;
    }

    private function url(MaintenanceVehicleProfile $profile): string
    {
        return self::BASE.$profile->id.'/meter-readings';
    }

    private function payload(string $value = '100.125', string $time = '2026-11-25T08:00:00+07:00', string $type = 'odometer_km'): array
    {
        return ['meter_type' => $type, 'reading_value' => $value, 'measured_at' => $time];
    }

    private function record(MaintenanceVehicleProfile $profile, string $value = '100.125', string $time = '2026-11-25T08:00:00+07:00', string $type = 'odometer_km'): TestResponse
    {
        return $this->postJson($this->url($profile), $this->payload($value, $time, $type));
    }

    private function correction(MaintenanceVehicleProfile $profile, int $id, string $expected, string $value): TestResponse
    {
        return $this->postJson($this->url($profile).'/'.$id.'/corrections', [
            'expected_reading_value' => $expected, 'reading_value' => $value,
            'reason' => 'Koreksi berdasarkan foto meter fisik.',
        ]);
    }

    public function test_guest_is_unauthorized(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $profile = $this->profile($actor);
        $this->getJson($this->url($profile))->assertUnauthorized();
        $this->postJson($this->url($profile), $this->payload())->assertUnauthorized();
    }

    public function test_meter_and_vehicle_scope_permissions_are_both_required(): void
    {
        $actor = $this->signIn(['maintenance.meters.view', 'maintenance.meters.record', 'maintenance.meters.correct']);
        $profile = $this->profile($actor);
        $this->getJson($this->url($profile))->assertForbidden();
        $this->record($profile)->assertForbidden();

        $actor->givePermissionTo(['maintenance.vehicles.view', 'maintenance.vehicles.manage']);
        $this->getJson($this->url($profile).'/latest')->assertForbidden();
        $this->record($profile)->assertForbidden();

        $this->signIn(['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
            'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies']);
        $this->getJson($this->url($profile))->assertForbidden();
        $this->record($profile)->assertForbidden();
        $this->assertDatabaseCount('maintenance_meter_readings', 0);
    }

    public function test_record_creates_manual_audit_and_normalizes_time_without_stock_mutation(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $stock = DB::table('stock_movements')->count();
        $balances = DB::table('inventory_balances')->count();

        $response = $this->record($profile)->assertCreated()
            ->assertJsonPath('data.reading_value', '100.125')
            ->assertJsonPath('data.measured_at', '2026-11-25T01:00:00+00:00')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.recorded_by', $actor->id)
            ->assertJsonPath('data.events.0.action', 'recorded')
            ->assertJsonPath('data.events.0.before_value', null)
            ->assertJsonPath('data.events.0.after_value', '100.125');
        $this->assertDatabaseHas('maintenance_meter_readings', [
            'id' => $response->json('data.id'), 'measured_at' => '2026-11-25 01:00:00',
        ]);
        $this->assertSame($stock, DB::table('stock_movements')->count());
        $this->assertSame($balances, DB::table('inventory_balances')->count());
    }

    public function test_both_meters_share_time_and_latest_is_per_type(): void
    {
        $profile = $this->profile($this->signIn());
        $url = $this->url($profile);
        $this->getJson($url.'/latest')->assertOk()
            ->assertJsonPath('data.odometer_km', null)->assertJsonPath('data.hourmeter_hours', null);
        $this->record($profile)->assertCreated();
        $this->record($profile, '5.5', type: 'hourmeter_hours')->assertCreated();
        $this->record($profile, '110', '2026-11-25T09:00:00+07:00')->assertCreated();
        $this->getJson($url.'/latest')->assertOk()
            ->assertJsonPath('data.odometer_km.reading_value', '110.000')
            ->assertJsonPath('data.hourmeter_hours.reading_value', '5.500');
        $this->getJson($url.'?meter_type=odometer_km&per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.reading_value', '110.000');
    }

    public function test_equivalent_time_duplicate_is_conflict_not_overwrite(): void
    {
        $profile = $this->profile($this->signIn());
        $this->record($profile)->assertCreated();
        $this->record($profile, '200', '2026-11-25T01:00:00Z')->assertStatus(409);
        $this->assertDatabaseCount('maintenance_meter_readings', 1);
        $this->assertDatabaseCount('maintenance_meter_reading_events', 1);
    }

    public function test_meter_mode_is_enforced(): void
    {
        $actor = $this->signIn();
        $km = $this->profile($actor, 'odometer_km');
        $hours = $this->profile($actor, 'hourmeter_hours');
        $this->record($km, '5', type: 'hourmeter_hours')->assertUnprocessable()->assertJsonValidationErrors('meter_type');
        $this->record($hours)->assertUnprocessable()->assertJsonValidationErrors('meter_type');
        $this->record($hours, '5', type: 'hourmeter_hours')->assertCreated();
        $this->assertDatabaseCount('maintenance_meter_readings', 1);
    }

    public function test_backdated_reading_must_fit_both_neighbors_and_equal_is_allowed(): void
    {
        $profile = $this->profile($this->signIn());
        $this->record($profile, '100')->assertCreated();
        $this->record($profile, '120', '2026-11-25T10:00:00+07:00')->assertCreated();
        foreach (['99', '121'] as $bad) {
            $this->record($profile, $bad, '2026-11-25T09:00:00+07:00')->assertUnprocessable()
                ->assertJsonValidationErrors('reading_value');
        }
        $this->record($profile, '110', '2026-11-25T09:00:00+07:00')->assertCreated();
        $this->record($profile, '119', '2026-11-25T11:00:00+07:00')->assertUnprocessable();
        $this->record($profile, '120', '2026-11-25T11:00:00+07:00')->assertCreated();
        $this->assertDatabaseCount('maintenance_meter_readings', 4);
        $this->assertDatabaseCount('maintenance_meter_reading_events', 4);
    }

    public function test_invalid_decimal_time_and_server_owned_fields_are_rejected(): void
    {
        $profile = $this->profile($this->signIn());
        $url = $this->url($profile);
        foreach (['-1', '1.1234', '1000000000000000', '1e3', 1.25] as $bad) {
            $this->postJson($url, array_replace($this->payload(), ['reading_value' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors('reading_value');
        }
        foreach (['2026-11-25 08:00:00', '2026-02-30T08:00:00+07:00', now('UTC')->addDay()->toIso8601String()] as $bad) {
            $this->record($profile, '1', $bad)->assertUnprocessable()->assertJsonValidationErrors('measured_at');
        }
        $this->postJson($url, $this->payload() + ['source' => 'external', 'recorded_by' => 999, 'vehicle_profile_id' => $profile->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['source', 'recorded_by', 'vehicle_profile_id']);
        $this->assertDatabaseCount('maintenance_meter_readings', 0);
        $this->record($profile, '999999999999999.999')->assertCreated()
            ->assertJsonPath('data.reading_value', '999999999999999.999');
    }

    public function test_correction_preserves_identity_and_original_recorded_event(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $id = $this->record($profile)->assertCreated()->json('data.id');
        $corrector = $this->signIn();
        $this->correction($profile, $id, '100.125', '105.5')->assertOk()
            ->assertJsonPath('data.recorded_by', $actor->id)
            ->assertJsonPath('data.corrected_by', $corrector->id)
            ->assertJsonPath('data.measured_at', '2026-11-25T01:00:00+00:00')
            ->assertJsonPath('data.events.0.after_value', '100.125')
            ->assertJsonPath('data.events.1.before_value', '100.125')
            ->assertJsonPath('data.events.1.after_value', '105.500')
            ->assertJsonPath('data.events.1.action', 'corrected');
        $this->getJson($this->url($profile).'/'.$id)->assertOk()->assertJsonCount(2, 'data.events');
        $this->assertDatabaseCount('maintenance_meter_readings', 1);
    }

    public function test_correction_requires_reason_and_correct_permission_and_immutable_fields(): void
    {
        $profile = $this->profile($this->signIn());
        $id = $this->record($profile)->assertCreated()->json('data.id');
        $url = $this->url($profile).'/'.$id.'/corrections';
        $this->signIn(self::RECORD);
        $this->correction($profile, $id, '100.125', '101')->assertForbidden();
        $this->signIn();
        $this->postJson($url, ['expected_reading_value' => '100.125', 'reading_value' => '101'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($url, [
            'expected_reading_value' => '100.125', 'reading_value' => '101',
            'reason' => 'Koreksi nilai meter fisik.', 'meter_type' => 'hourmeter_hours', 'measured_at' => '2026-11-24T08:00:00+07:00',
        ])->assertUnprocessable()->assertJsonValidationErrors(['meter_type', 'measured_at']);
        $this->assertDatabaseCount('maintenance_meter_reading_events', 1);
    }

    public function test_correction_cannot_cross_neighbors_or_apply_stale_value_and_noop_has_no_audit(): void
    {
        $profile = $this->profile($this->signIn());
        $this->record($profile, '100')->assertCreated();
        $id = $this->record($profile, '110', '2026-11-25T09:00:00+07:00')->assertCreated()->json('data.id');
        $this->record($profile, '120', '2026-11-25T10:00:00+07:00')->assertCreated();
        foreach (['99', '121'] as $bad) {
            $this->correction($profile, $id, '110', $bad)->assertUnprocessable()->assertJsonValidationErrors('reading_value');
        }
        $this->correction($profile, $id, '110', '115')->assertOk();
        $this->correction($profile, $id, '110', '116')->assertStatus(409);
        $this->correction($profile, $id, '115', '115.000')->assertOk();
        $this->assertDatabaseCount('maintenance_meter_reading_events', 4);
        $this->assertDatabaseHas('maintenance_meter_readings', ['id' => $id, 'reading_value' => '115.000']);
    }

    public function test_foreign_profile_reading_is_not_accessible_and_no_delete_route(): void
    {
        $actor = $this->signIn();
        $first = $this->profile($actor);
        $other = $this->profile($actor);
        $id = $this->record($first)->assertCreated()->json('data.id');
        $this->getJson($this->url($other).'/'.$id)->assertNotFound();
        $this->correction($other, $id, '100.125', '101')->assertNotFound();
        $this->deleteJson($this->url($first).'/'.$id)->assertStatus(405);
        $this->assertDatabaseCount('maintenance_meter_readings', 1);
    }

    public function test_inactive_asset_allows_history_but_rejects_writes(): void
    {
        $profile = $this->profile($this->signIn());
        $id = $this->record($profile)->assertCreated()->json('data.id');
        $profile->asset->is_active = false;
        $profile->asset->save();
        $this->record($profile, '110', '2026-11-26T08:00:00+07:00')->assertStatus(409);
        $this->correction($profile, $id, '100.125', '101')->assertStatus(409);
        $this->getJson($this->url($profile))->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseCount('maintenance_meter_reading_events', 1);
    }

    private function failMeterAudit(callable $operation): void
    {
        // Isolate the injected listener. Restore the original dispatcher
        // even when the Action or an assertion throws.
        $original = MaintenanceMeterReadingEvent::getEventDispatcher();
        $this->assertNotNull($original);
        MaintenanceMeterReadingEvent::setEventDispatcher(clone $original);
        MaintenanceMeterReadingEvent::creating(static function (): void {
            throw new \RuntimeException('Injected meter audit failure');
        });

        try {
            $operation();
            $this->fail('Meter write must roll back when audit persistence fails.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected meter audit failure', $exception->getMessage());
        } finally {
            MaintenanceMeterReadingEvent::setEventDispatcher($original);
        }
    }

    public function test_record_rolls_back_when_audit_write_fails(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $payload = $this->payload();

        $this->failMeterAudit(fn () => app(SaveMaintenanceMeterReading::class)
            ->record((int) $profile->id, $payload, $actor));

        $this->assertDatabaseCount('maintenance_meter_readings', 0);
        $this->assertDatabaseCount('maintenance_meter_reading_events', 0);

        // The same natural key can be used again after rollback.
        $this->record($profile)->assertCreated();
        $this->assertDatabaseCount('maintenance_meter_readings', 1);
        $this->assertDatabaseCount('maintenance_meter_reading_events', 1);
    }

    public function test_correction_rolls_back_value_and_metadata_when_audit_write_fails(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $id = $this->record($profile)->assertCreated()->json('data.id');
        $before = DB::table('maintenance_meter_readings')->where('id', $id)->sole();
        $payload = [
            'expected_reading_value' => '100.125',
            'reading_value' => '105.000',
            'reason' => 'Koreksi berdasarkan foto meter fisik.',
        ];

        $this->failMeterAudit(fn () => app(SaveMaintenanceMeterReading::class)
            ->correct((int) $profile->id, (int) $id, $payload, $actor));

        $this->assertEquals($before, DB::table('maintenance_meter_readings')->where('id', $id)->sole());
        $this->assertDatabaseCount('maintenance_meter_reading_events', 1);
        $this->correction($profile, (int) $id, '100.125', '105.000')->assertOk();
        $this->assertDatabaseCount('maintenance_meter_reading_events', 2);
    }

    public function test_mode_change_is_allowed_before_history_but_rejected_after_first_reading(): void
    {
        $profile = $this->profile($this->signIn(), 'odometer_km');
        $url = self::BASE.$profile->id;
        $this->patchJson($url, ['meter_mode' => 'both', 'reason' => 'Penyesuaian mode meter kendaraan.'])->assertOk();
        $this->record($profile)->assertCreated();
        $this->patchJson($url, ['meter_mode' => 'hourmeter_hours', 'reason' => 'Penyesuaian mode meter kendaraan.'])->assertStatus(409);
        $this->patchJson($url, ['meter_mode' => 'both', 'reason' => 'Nilai sama tanpa perubahan mode.'])->assertOk();
        $this->patchJson($url, ['brand' => 'Toyota', 'reason' => 'Koreksi metadata kendaraan.'])->assertOk();
        $this->assertSame('both', $profile->fresh()->meter_mode);
        $this->assertDatabaseCount('maintenance_vehicle_profile_events', 2);
    }
}
