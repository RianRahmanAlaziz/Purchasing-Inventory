<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Models\InventoryBalance;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Domain\Maintenance\Actions\ConfigureMaintenanceCompanyScope;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\SaveMaintenanceVehicleProfile;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceCompanyScopeMode;
use App\Domain\Maintenance\Queries\BuildMaintenanceGaDashboard;
use App\Domain\Maintenance\Queries\ListVehicleCompliance;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class MaintenanceMultiCompanyAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['maintenance.company-scopes.manage', 'maintenance.ga-dashboard.view', 'maintenance.ga-reports.export']);
    }

    private function actor(array $permissions = []): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('multi-scope-'.Str::uuid(), 'web'));
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function fixture(): array
    {
        return [$this->actor(['maintenance.company-scopes.manage']), $this->actor(['maintenance.ga-dashboard.view']),
            Company::create(['name' => 'PT Scope '.Str::uuid()]), Company::create(['name' => 'PT Scope '.Str::uuid()])];
    }

    private function input(User $user, string $mode = 'all', array $ids = []): array
    {
        return ['mode' => $mode, 'company_ids' => $ids, 'reason' => 'Verified assigned responsibility',
            'version' => app(ResolveMaintenanceCompanyScope::class)->version((int) $user->id), 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_explicit_all_covers_new_active_companies_without_granting_permissions(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $this->assertFalse($scope->allows($user, $a->id));
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user));
        $this->assertTrue($scope->allows($user, $a->id));
        $new = Company::create(['name' => 'New PT']);
        $this->assertTrue($scope->allows($user, $new->id));
        $this->assertFalse($user->can('maintenance.company-scopes.manage'));
        $this->assertFalse($user->can('maintenance.ga-reports.export'));
        $new->delete();
        $this->assertFalse($scope->allows($user, $new->id));
        $user->update(['is_active' => false]);
        $this->assertFalse($scope->allows($user, $a->id));
    }

    public function test_selected_retains_legacy_grants_and_empty_selected_means_no_access(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        $scope = app(ResolveMaintenanceCompanyScope::class);
        app(ChangeMaintenanceCompanyScope::class)->execute($user->id, $a->id, true, 'Existing verified scope', (string) Str::uuid(), $admin);
        $this->assertTrue($scope->allows($user, $a->id));
        $this->assertFalse($scope->allows($user, $b->id));
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user));
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user, 'selected', [$a->id]));
        $this->assertTrue($scope->allows($user, $a->id));
        $this->assertFalse($scope->allows($user, $b->id));
        $new = Company::create(['name' => 'New excluded PT']);
        $this->assertFalse($scope->allows($user, $new->id));
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user, 'selected'));
        $this->assertSame([], $scope->companyIds($user));
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/maintenance/ga-dashboard')->assertForbidden();
    }

    public function test_super_admin_defaults_to_active_all_but_still_needs_action_permission(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->assertTrue(app(ResolveMaintenanceCompanyScope::class)->allows($user, $a->id));
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/maintenance/ga-dashboard')->assertOk()->assertJsonPath('data.company_id', null);
        $this->getJson('/api/v1/maintenance/ga-dashboard/export')->assertForbidden();
        $user->revokePermissionTo('maintenance.ga-dashboard.view');
        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/v1/maintenance/ga-dashboard')->assertForbidden();
    }

    public function test_scope_admin_is_authorized_audited_idempotent_and_versioned(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        $url = '/api/v1/users/'.$user->id.'/maintenance-scope';
        $input = $this->input($user);
        Sanctum::actingAs($user);
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, $input)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->getJson($url)->assertOk()->assertJsonPath('data.mode', 'selected')->assertJsonPath('data.version', 0);
        $this->putJson($url, $input)->assertOk()->assertJsonPath('data.replayed', false)->assertJsonPath('data.event.before_mode', 'selected')->assertJsonPath('data.event.mode', 'all');
        $this->putJson($url, $input)->assertOk()->assertJsonPath('data.replayed', true);
        $this->putJson($url, [...$input, 'mode' => 'selected'])->assertConflict();
        $this->putJson($url, [...$input, 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->putJson('/api/v1/users/'.$admin->id.'/maintenance-scope', $this->input($admin))->assertForbidden();
        $this->assertSame(1, MaintenanceCompanyScopeMode::query()->where('user_id', $user->id)->count());
        $this->getJson($url)->assertOk()->assertJsonPath('data.mode', 'all')->assertJsonPath('data.version', 1)->assertJsonPath('data.history.0.reason', $input['reason']);
    }

    public function test_scope_change_rolls_back_if_company_invalid_and_corrupt_modes_fail_closed(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        $b->delete();
        Sanctum::actingAs($admin);
        $url = '/api/v1/users/'.$user->id.'/maintenance-scope';
        $this->putJson($url, $this->input($user, 'selected', [$a->id, $b->id]))->assertUnprocessable();
        $this->assertSame(0, app(ResolveMaintenanceCompanyScope::class)->version($user->id));
        $this->putJson($url, $this->input($user))->assertOk();
        DB::table('maintenance_company_scope_modes')->where('user_id', $user->id)->update(['before_mode' => 'all']);
        $this->assertSame([], app(ResolveMaintenanceCompanyScope::class)->companyIds($user));
    }

    public function test_dashboard_selected_all_single_and_export_scope_agree(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user, 'selected', [$a->id, $b->id]));
        Sanctum::actingAs($user);
        $base = '/api/v1/maintenance/ga-dashboard';
        $this->getJson($base)->assertOk()->assertJsonPath('data.company_id', null)->assertJsonCount(2, 'data.companies')->assertJsonPath('data.company_ids', [$a->id, $b->id]);
        $this->getJson($base.'?company_id='.$a->id)->assertOk()->assertJsonPath('data.company_id', $a->id)->assertJsonCount(1, 'data.companies');
        $this->getJson($base.'?company_id=all')->assertUnprocessable();
        $new = Company::create(['name' => 'Not authorized']);
        $this->getJson($base.'?company_id='.$new->id)->assertForbidden();
        $this->getJson($base.'/export')->assertForbidden();
        $user->givePermissionTo('maintenance.ga-reports.export');
        Sanctum::actingAs($user->fresh());
        $response = $this->get($base.'/export');
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString($a->name, $response->getContent());
        $this->assertStringNotContainsString($new->name, $response->getContent());
    }

    public function test_legacy_global_permissions_do_not_replace_explicit_company_scope(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies']);
        $user->givePermissionTo(['maintenance.assets.view', 'maintenance.assets.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies']);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/maintenance/assets')->assertForbidden();
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $user->id, $this->input($user, 'selected', [$a->id]));
        foreach ([$a, $b] as $company) {
            $asset = new MaintenanceAsset;
            $asset->forceFill(['company_id' => $company->id, 'asset_code' => 'SCOPE-'.Str::uuid(), 'sequence_number' => 1,
                'asset_name' => $company->name, 'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                'registered_by' => $admin->id, 'registered_at' => now(), 'is_active' => true])->save();
            if ($company->id === $b->id) {
                $foreign = $asset;
            }
        }
        $this->getJson('/api/v1/maintenance/assets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.company.id', $a->id);
        $this->getJson('/api/v1/maintenance/assets?company_id='.$b->id)->assertForbidden();
        $this->getJson('/api/v1/maintenance/assets/'.$foreign->id)->assertForbidden();
        try {
            app(SaveMaintenanceVehicleProfile::class)->create([
                'asset_id' => $foreign->id, 'meter_mode' => 'odometer_km', 'reason' => 'Cross-company attempt',
            ], $user);
            $this->fail('Foreign asset profile must be denied.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('maintenance_vehicle_profiles', ['asset_id' => $foreign->id]);
    }

    public function test_aggregate_counts_unique_skus_and_weights_km_denominators(): void
    {
        [$admin, $user, $a, $b] = $this->fixture();
        // Test double for the existing obligation evaluator, never runtime mock data.
        app()->instance(ListVehicleCompliance::class, new class($a->id)
        {
            public function __construct(private int $firstCompany) {}

            public function paginate(string $date, mixed $asOf, int $companyId, mixed $status, int $perPage, int $page, callable $observe): void
            {
                $counts = $companyId === $this->firstCompany ? ['on_time' => 8, 'late' => 2] : ['on_time' => 1, 'overdue' => 99];
                foreach ($counts as $state => $count) {
                    for ($index = 0; $index < $count; $index++) {
                        $observe(['obligation_status' => $state]);
                    }
                }
            }
        });
        $category = Category::create(['code' => 'SCOPE-'.Str::random(10), 'name' => 'Scope stationery', 'is_active' => true, 'is_atk' => true]);
        $item = Item::create(['category_id' => $category->id, 'sku' => 'SCOPE-'.Str::uuid(), 'name' => 'Stationery', 'unit' => 'pcs', 'item_type' => 'consumable', 'minimum_stock' => '5.000', 'is_active' => true]);
        foreach ([[$a->id, '3.000'], [$b->id, '7.000']] as [$companyId, $quantity]) {
            InventoryBalance::create(['item_id' => $item->id, 'company_id' => $companyId, 'location_key' => $companyId, 'quantity' => $quantity]);
        }
        $report = app(BuildMaintenanceGaDashboard::class)->aggregate(null, [$a->id, $b->id], '2026-12-01', '2026-12-01', '2026-12-31', CarbonImmutable::parse('2026-12-23', 'UTC'));
        $this->assertSame(110, $report['km_compliance']['evaluated_obligations']);
        $this->assertSame(8.18, $report['km_compliance']['on_time_percent']);
        $this->assertSame(1, $report['atk']['total_skus']);
        $this->assertSame(1, $report['atk']['low_stock_skus']);
    }

    public function test_no_company_scope_preserves_employee_own_unclassified_intake_and_cancellation(): void
    {
        [$admin, $user] = $this->fixture();
        app(ModulePermissionRegistrar::class)->register(['maintenance.requests.create', 'maintenance.requests.view', 'maintenance.requests.cancel-own']);
        $user->givePermissionTo(['maintenance.requests.create', 'maintenance.requests.view', 'maintenance.requests.cancel-own']);
        $this->assertSame([], app(ResolveMaintenanceCompanyScope::class)->companyIds($user));
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'reported_asset_text' => 'Unidentified workstation', 'description' => 'Needs inspection', 'idempotency_key' => (string) Str::uuid(),
        ], $user)['row'];
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk();
        app(ModulePermissionRegistrar::class)->register(['maintenance.requests.view-all-companies']);
        $user->givePermissionTo('maintenance.requests.view-all-companies');
        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk();
        $this->getJson('/api/v1/maintenance/requests')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/maintenance/requests/'.$row->id.'/cancel', [
            'reason' => 'No longer needed', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
    }

    public function test_selected_reviewer_cannot_reclassify_a_foreign_request_into_their_company(): void
    {
        [$admin, $reviewer, $a, $b] = $this->fixture();
        $permissions = ['maintenance.requests.create', 'maintenance.requests.create-all-companies', 'maintenance.requests.view', 'maintenance.requests.view-all-companies', 'maintenance.requests.review', 'maintenance.assets.view', 'maintenance.assets.view-all-companies'];
        app(ModulePermissionRegistrar::class)->register($permissions);
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $admin->givePermissionTo($permissions);
        $reviewer->givePermissionTo($permissions);
        app(ConfigureMaintenanceCompanyScope::class)->execute($admin, $reviewer->id, $this->input($reviewer, 'selected', [$a->id]));
        $assets = [];
        foreach ([$a, $b] as $company) {
            $asset = new MaintenanceAsset;
            $asset->forceFill(['company_id' => $company->id, 'asset_code' => 'SCOPE-'.Str::uuid(), 'sequence_number' => 1,
                'asset_name' => 'Synthetic reviewed asset', 'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                'registered_by' => $admin->id, 'registered_at' => now(), 'is_active' => true])->save();
            $assets[] = $asset;
        }
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'asset_id' => $assets[1]->id, 'description' => 'Foreign request', 'idempotency_key' => (string) Str::uuid(),
        ], $admin)['row'];
        Sanctum::actingAs($reviewer);
        $this->postJson('/api/v1/maintenance/requests/'.$row->id.'/review', [
            'asset_id' => $assets[0]->id, 'reason' => 'Attempt to change company', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->assertDatabaseMissing('maintenance_request_transitions', ['request_id' => $row->id]);
    }
}
