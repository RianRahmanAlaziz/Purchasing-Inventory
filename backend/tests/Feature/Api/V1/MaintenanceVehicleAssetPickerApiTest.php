<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceVehicleAssetPickerApiTest extends TestCase
{
    use DatabaseTransactions;

    private const ASSET_VIEW = [
        'maintenance.assets.view',
        'maintenance.assets.view-all-companies',
    ];

    private const VEHICLE_VIEW = [
        'maintenance.vehicles.view',
        'maintenance.vehicles.view-all-companies',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);

        app(ModulePermissionRegistrar::class)->register(
            array_merge(self::ASSET_VIEW, self::VEHICLE_VIEW)
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(array $permissions): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $role = Role::findOrCreate('test_vehicle_picker_'.Str::random(12), 'web');
        $actor->assignRole($role);
        $actor->givePermissionTo($permissions);
        $this->maintenanceAllCompaniesFixture($actor);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function asset(User $actor, Company $company, int $sequence): MaintenanceAsset
    {
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id,
            'sequence_number' => $sequence,
            'asset_code' => 'PICK-'.Str::upper(Str::random(14)),
            'asset_name' => 'Synthetic vehicle',
            'asset_type' => 'vehicle',
            'registration_source' => 'legacy_manual',
            'registered_by' => $actor->id,
            'registered_at' => now(),
            'is_active' => true,
        ])->save();

        return $asset;
    }

    public function test_picker_excludes_assets_with_existing_profile(): void
    {
        $actor = $this->signIn(array_merge(self::ASSET_VIEW, self::VEHICLE_VIEW));
        $company = Company::query()->create(['name' => 'PT PICKER '.Str::random(12)]);
        $available = $this->asset($actor, $company, 1);
        $registered = $this->asset($actor, $company, 2);

        $profile = new MaintenanceVehicleProfile();
        $profile->forceFill([
            'asset_id' => $registered->id,
            'meter_mode' => 'odometer_km',
            'created_by' => $actor->id,
        ])->save();

        $path = '/api/v1/maintenance/assets?company_id='.$company->id.'&asset_type=vehicle&is_active=1';

        $this->getJson($path)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($path.'&without_vehicle_profile=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $available->id);
    }

    public function test_picker_filter_requires_vehicle_read_permissions(): void
    {
        $this->signIn(self::ASSET_VIEW);

        $this->getJson('/api/v1/maintenance/assets?without_vehicle_profile=1')
            ->assertForbidden();
    }
}
