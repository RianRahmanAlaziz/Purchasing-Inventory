<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceWorkOrderReadApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private bool $fixtureReady = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        if (! $this->fixtureReady) {
            foreach ([
                '2026_12_14_090005_register_maintenance_request_review_permission.php',
                '2026_12_14_090006_register_maintenance_request_decision_permissions.php',
                '2026_12_14_090007_register_maintenance_request_resolution_permission.php',
                '2026_12_14_090009_register_maintenance_request_cancellation_permissions.php',
                '2026_12_14_090013_register_maintenance_work_order_conversion_permission.php',
                '2026_12_14_090014_register_maintenance_work_order_read_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('wo_read_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(string $status = 'approved'): array
    {
        $owner = $this->actor(['maintenance.requests.create', 'maintenance.requests.cancel-own', ...self::CONVERT,
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        $reviewer = $this->actor([...self::SCOPE, 'maintenance.requests.review',
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'reported_asset_text' => 'Synthetic asset',
            'description' => 'Synthetic report',
            'idempotency_key' => (string) Str::uuid(),
        ], $owner)['row'];
        $company = Company::query()->create(['name' => 'PT Decision '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'DEC-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        if ($status !== 'requested') {
            app(ReviewMaintenanceRequest::class)->execute((string) $row->id, [
                'asset_id' => (int) $asset->id,
                'reason' => 'Asset verified',
                'idempotency_key' => (string) Str::uuid(),
            ], $reviewer);
        }
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve',
            'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        if (in_array($status, ['approved', 'rejected'], true)) {
            app(DecideMaintenanceRequest::class)->execute((string) $row->id, $status, [
                'reason' => 'Independent decision',
                'idempotency_key' => (string) Str::uuid(),
            ], $checker);
        }
        return [$row, $asset, $owner, $reviewer, $checker, [
            'reason' => 'Technical work required',
            'scope_description' => 'Inspect and repair asset',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'convert-to-work-order'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    private const BASE = '/api/v1/maintenance/work-orders';

    private function converted(): array
    {
        [$row, $asset, $owner, , , $payload] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        $result = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $payload, $creator);

        return [$result['work_order'], $row, $asset, $owner, $creator];
    }

    public function test_migration_registers_permissions_without_role_grants(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090014_register_maintenance_work_order_read_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_authorized_list_and_detail_use_validated_state_and_explicit_fields(): void
    {
        [$wo, $row, $asset] = $this->converted();
        Sanctum::actingAs($this->actor(self::READ));
        $list = $this->getJson(self::BASE.'?work_order_no='.$wo->work_order_no)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.id', (int) $wo->id)
            ->assertJsonPath('data.0.status', 'draft')
            ->assertJsonPath('data.0.status_reason_code', 'recorded_history')
            ->assertJsonPath('data.0.sequence_no', 0)
            ->assertJsonMissingPath('data.0.scope_description');
        $detail = $this->getJson(self::BASE.'/'.$wo->id)->assertOk()
            ->assertJsonPath('data.request_id', (int) $row->id)
            ->assertJsonPath('data.asset_id', (int) $asset->id)
            ->assertJsonPath('data.company_id', (int) $asset->company_id)
            ->assertJsonPath('data.work_type', 'corrective')
            ->assertJsonPath('data.scope_description', $wo->scope_description);
        foreach ([$list, $detail] as $response) {
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString($wo->idempotency_key, $response->getContent());
            $this->assertStringNotContainsString($wo->fingerprint, $response->getContent());
        }
        foreach (['idempotency_key', 'fingerprint', 'created_by', 'non_cancelled_request_id', 'events', 'request', 'asset', 'company'] as $field) {
            $detail->assertJsonMissingPath('data.'.$field);
        }
    }

    public function test_guest_and_each_missing_permission_are_forbidden(): void
    {
        [$wo] = $this->converted();
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->getJson(self::BASE.'/'.$wo->id)->assertUnauthorized();
        foreach (self::READ as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::READ, [$missing]))));
            $this->getJson(self::BASE)->assertForbidden();
            $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        }
    }

    public function test_requester_creator_and_own_request_read_do_not_grant_wo_access(): void
    {
        [$wo, , , $owner, $creator] = $this->converted();
        foreach ([$owner, $creator] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson(self::BASE)->assertForbidden();
            $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        }
        $own = $this->actor(['maintenance.requests.view', 'maintenance.work-orders.view']);
        Sanctum::actingAs($own);
        $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
    }

    public function test_revoked_inactive_and_roleless_nonemployee_cannot_read(): void
    {
        [$wo] = $this->converted();
        $actor = $this->actor(self::READ);
        Sanctum::actingAs($actor);
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk();
        $actor->revokePermissionTo('maintenance.work-orders.view-all-companies');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        $actor->givePermissionTo('maintenance.work-orders.view-all-companies');
        $actor->forceFill(['is_active' => false])->save();
        $this->getJson(self::BASE)->assertForbidden();
        $roleless = User::factory()->create(['is_active' => true]);
        $roleless->givePermissionTo(self::READ);
        Sanctum::actingAs($roleless);
        $this->getJson(self::BASE)->assertForbidden();
    }

    public function test_exact_number_filter_and_missing_detail(): void
    {
        [$wo] = $this->converted();
        Sanctum::actingAs($this->actor(self::READ));
        $this->getJson(self::BASE.'?work_order_no='.urlencode($wo->work_order_no))->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson(self::BASE.'?work_order_no=NO-SUCH-'.Str::uuid())->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('meta.pagination.total', 0);
        $this->getJson(self::BASE.'/0')->assertNotFound();
    }

    public function test_pagination_is_bounded_and_ordered(): void
    {
        [$first] = $this->converted();
        [$second] = $this->converted();
        Sanctum::actingAs($this->actor(self::READ));
        $before = MaintenanceWorkOrder::query()->count();
        // Compute expected order independently from the API response; the
        // test database can contain other persisted fixtures.
        $expected = MaintenanceWorkOrder::query()->orderByDesc('created_at')->orderByDesc('id')->limit(2)->pluck('id')->all();
        foreach ([1, 2] as $page) {
            $this->getJson(self::BASE.'?page='.$page.'&per_page=1')->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', (int) $expected[$page - 1])
                ->assertJsonPath('meta.pagination.current_page', $page)
                ->assertJsonPath('meta.pagination.per_page', 1)
                ->assertJsonPath('meta.pagination.total', $before);
        }
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_unknown_filters_bad_pagination_and_detail_parameters_are_rejected(): void
    {
        [$wo] = $this->converted();
        Sanctum::actingAs($this->actor(self::READ));
        foreach (['status=draft', 'company_id=1', 'page=0', 'page=100001', 'per_page=101', 'per_page=0', 'work_order_no[]=x', 'work_order_no='] as $query) {
            $this->getJson(self::BASE.'?'.$query)->assertUnprocessable();
        }
        $this->getJson(self::BASE.'/'.$wo->id.'?include=events')->assertUnprocessable();
        $this->json('GET', self::BASE, ['per_page' => 1])->assertUnprocessable();
    }

    public function test_inconsistent_header_is_reported_unknown_without_unverified_details(): void
    {
        [$wo] = $this->converted();
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        Sanctum::actingAs($this->actor(self::READ));
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()
            ->assertJsonPath('data.status', 'unknown')
            ->assertJsonPath('data.status_reason_code', 'work_order_history_inconsistent')
            ->assertJsonPath('data.scope_description', null)
            ->assertJsonPath('data.request_id', null)
            ->assertJsonPath('data.asset_id', null)
            ->assertJsonPath('data.company_id', null);
        $this->getJson(self::BASE.'?work_order_no='.$wo->work_order_no)->assertOk()
            ->assertJsonPath('data.0.status', 'unknown');
    }

    public function test_orphan_and_unapproved_standalone_headers_fail_closed(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        Sanctum::actingAs($this->actor(self::READ));
        foreach ([$row->id, null] as $requestId) {
            $wo = new MaintenanceWorkOrder();
            $wo->forceFill([
                'request_id' => $requestId, 'asset_id' => $asset->id, 'company_id' => $asset->company_id,
                'work_order_no' => 'TEST-'.Str::uuid(), 'work_type' => 'corrective', 'status' => 'draft',
                'scope_description' => 'Unverified fixture', 'created_by' => $creator->id, 'created_at' => now(),
                'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
            ])->save();
            $this->getJson(self::BASE.'/'.$wo->id)->assertOk()
                ->assertJsonPath('data.status', 'unknown')
                ->assertJsonPath('data.scope_description', null)
                ->assertJsonPath('data.request_id', null);
        }
    }

    public function test_reads_preserve_history_and_do_not_recertify_asset_activity(): void
    {
        [$wo, $row, $asset] = $this->converted();
        $asset->forceFill(['is_active' => false])->save();
        $before = $wo->fresh()->getAttributes();
        $assetBefore = $asset->fresh()->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        Sanctum::actingAs($this->actor(self::READ));
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->getJson(self::BASE.'?work_order_no='.$wo->work_order_no)->assertOk();
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->get()->map->getAttributes()->all());
        $this->assertSame(0, $wo->events()->count());
    }
}
