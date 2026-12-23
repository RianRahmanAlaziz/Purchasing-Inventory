<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\CancelMaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
use RuntimeException;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAssignedWorkOrderApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private const ASSIGN = [...self::READ, 'maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies'];

    private const EXECUTE = ['maintenance.work-orders.be-assigned', 'maintenance.work-orders.execute-all-companies',
        'maintenance.work-orders.start', 'maintenance.work-orders.complete'];

    private const VERIFY = [...self::READ, 'maintenance.work-orders.verify-all-companies',
        'maintenance.work-orders.return-for-rework', 'maintenance.work-orders.close'];

    private const CANCEL = [...self::READ, 'maintenance.work-orders.cancel', 'maintenance.work-orders.cancel-all-companies'];

    private const REQUEST_AUDIT = [...self::SCOPE, 'maintenance.requests.view-history'];
    private const WO_AUDIT = [...self::READ, 'maintenance.work-orders.view-history'];

    private const ASSIGNED_READ = ['maintenance.work-orders.be-assigned',
        'maintenance.work-orders.execute-all-companies', 'maintenance.work-orders.view-assigned'];
    private const MINE = '/api/v1/maintenance/my-work-orders';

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
                '2026_12_14_090015_register_maintenance_work_order_assignment_permissions.php',
                '2026_12_14_090017_register_maintenance_work_order_execution_permissions.php',
                '2026_12_14_090019_register_maintenance_work_order_verification_permissions.php',
                '2026_12_14_090021_register_maintenance_work_order_cancellation_permissions.php',
                '2026_12_14_090022_register_maintenance_activity_history_permissions.php',
                '2026_12_15_090023_register_maintenance_assigned_work_order_read_permission.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('assigned_read_'.Str::lower(Str::random(12)), 'web'));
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

    private function payload(User $pic, int $sequence = 0, string $mode = 'internal'): array
    {
        return [
            'assignee_id' => (int) $pic->id, 'expected_sequence_no' => $sequence,
            'planned_at' => '2027-01-05T08:30:00+07:00', 'execution_mode' => $mode,
            'reason' => 'Assign accountable PIC', 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function pic(): User
    {
        return $this->actor([...self::EXECUTE, 'maintenance.work-orders.view-assigned']);
    }

    private function endpoint(MaintenanceWorkOrder $wo, string $operation = 'start'): string
    {
        return self::BASE.'/'.$wo->id.'/'.$operation;
    }

    private function assigned(string $mode = 'internal', ?User $pic = null): array
    {
        [$wo, $row, $asset] = $this->converted();
        $pic ??= $this->pic();
        $dispatcher = $this->actor(self::ASSIGN);
        app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'assign', $this->payload($pic, 0, $mode), $dispatcher);

        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function executionPayload(int $sequence = 1, bool $complete = false): array
    {
        return [
            'expected_sequence_no' => $sequence, 'reason' => 'Record work activity',
            'idempotency_key' => (string) Str::uuid(),
            ...($complete ? ['actual_work' => 'Inspected and repaired component', 'work_result' => 'Functional test successful'] : []),
        ];
    }

    private function startAs(MaintenanceWorkOrder $wo, User $pic): array
    {
        $payload = $this->executionPayload();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo), $payload)->assertOk();

        return $payload;
    }

    private function completed(?User $pic = null): array
    {
        [$wo, $row, $asset, $pic, $dispatcher] = $this->assigned(pic: $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function verification(int $sequence = 3): array
    {
        return ['expected_sequence_no' => $sequence, 'reason' => 'Independent review result',
            'idempotency_key' => (string) Str::uuid()];
    }

    private function cancellation(int $seq = 0): array
    {
        return ['expected_sequence_no' => $seq, 'reason' => 'Cancel unstarted work', 'idempotency_key' => (string) Str::uuid()];
    }

    private function replacement(): array
    {
        return ['reason' => 'Replacement needed', 'scope_description' => 'Revised scope', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_permission_definition_does_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_15_090023_register_maintenance_assigned_work_order_read_permission.php');
        $migration->up();
        $this->assertDatabaseHas('permissions', ['name' => 'maintenance.work-orders.view-assigned', 'guard_name' => 'web']);
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_only_current_assigned_work_is_visible_and_global_routes_remain_forbidden(): void
    {
        [$wo, $row, $asset, $pic] = $this->assigned();
        [$other] = $this->assigned();
        [$draft] = $this->converted();
        Sanctum::actingAs($pic);
        $response = $this->getJson(self::MINE)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (int) $wo->id)
            ->assertJsonPath('data.0.status', 'assigned')
            ->assertJsonPath('data.0.asset_id', (int) $asset->id)
            ->assertJsonMissingPath('data.0.request_id')->assertJsonMissingPath('data.0.scope_description')
            ->assertJsonMissingPath('meta.pagination.total');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $detail = $this->getJson(self::MINE.'/'.$wo->id)->assertOk()
            ->assertJsonPath('data.scope_description', 'Inspect and repair asset')
            ->assertJsonPath('data.assignee_id', (int) $pic->id)
            ->assertJsonPath('data.sequence_no', 1)->assertJsonMissingPath('data.request_id')
            ->assertJsonMissingPath('data.fingerprint')->assertJsonMissingPath('data.idempotency_key');
        $this->assertStringNotContainsString($wo->fingerprint, $detail->getContent());
        $this->assertStringNotContainsString($wo->idempotency_key, $detail->getContent());
        $this->getJson(self::MINE.'/'.$other->id)->assertNotFound();
        $this->getJson(self::MINE.'/'.$draft->id)->assertNotFound();
        $this->getJson(self::BASE)->assertForbidden();
        $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        $this->getJson($this->endpoint($wo, 'history'))->assertForbidden();
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertForbidden();
    }

    public function test_latest_assignment_revokes_old_pic_access_without_granting_global_access(): void
    {
        [$wo, , , $old, $dispatcher] = $this->assigned();
        $next = $this->pic();
        Sanctum::actingAs($old);
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk();
        app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'reassign', $this->payload($next, 1), $dispatcher);
        $this->getJson(self::MINE)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::MINE.'/'.$wo->id)->assertNotFound();
        Sanctum::actingAs($next);
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk()->assertJsonPath('data.sequence_no', 2)
            ->assertJsonPath('data.assignee_id', (int) $next->id);
        $this->getJson(self::BASE)->assertForbidden();
    }

    public function test_in_progress_completed_and_rework_are_visible_until_terminal_state(): void
    {
        [$wo, , , $pic] = $this->assigned('vendor');
        $verifier = $this->actor(self::VERIFY);
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo), $this->executionPayload())->assertOk();
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(2, true))->assertOk();
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.last_work_result', 'Functional test successful');
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'return_for_rework', $this->verification(), $verifier);
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(4, true))->assertOk();
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $this->verification(5), $verifier);
        $this->getJson(self::MINE)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::MINE.'/'.$wo->id)->assertNotFound();
    }

    public function test_cancelled_assignment_disappears_and_replacement_requires_new_assignment(): void
    {
        [$wo, $row, , $pic] = $this->assigned();
        app(CancelMaintenanceWorkOrder::class)->execute((string) $wo->id, $this->cancellation(1), $this->actor(self::CANCEL));
        $next = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $this->replacement(), $this->actor(self::CONVERT))['work_order'];
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::MINE.'/'.$wo->id)->assertNotFound();
        $this->getJson(self::MINE.'/'.$next->id)->assertNotFound();
        app(AssignMaintenanceWorkOrder::class)->execute((string) $next->id, 'assign', $this->payload($pic), $this->actor(self::ASSIGN));
        $this->getJson(self::MINE)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (int) $next->id);
    }

    public function test_guest_and_missing_permissions_are_denied(): void
    {
        [$wo] = $this->assigned();
        $this->getJson(self::MINE)->assertUnauthorized();
        $this->getJson(self::MINE.'/'.$wo->id)->assertUnauthorized();
        foreach (self::ASSIGNED_READ as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::ASSIGNED_READ, [$missing]))));
            $this->getJson(self::MINE)->assertForbidden();
            $this->getJson(self::MINE.'/'.$wo->id)->assertForbidden();
        }
    }

    public function test_read_only_pic_does_not_gain_execution_or_audit_permissions(): void
    {
        $pic = $this->actor(self::ASSIGNED_READ);
        [$wo] = $this->assigned(pic: $pic);
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk();
        $this->postJson($this->endpoint($wo), $this->executionPayload())->assertForbidden();
        $this->getJson($this->endpoint($wo, 'history'))->assertForbidden();
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_revoked_permission_and_inactive_pic_are_denied(): void
    {
        [$wo, , , $pic] = $this->assigned();
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk();
        $pic->revokePermissionTo('maintenance.work-orders.view-assigned');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson(self::MINE)->assertForbidden();
        $pic->givePermissionTo('maintenance.work-orders.view-assigned');
        $pic->forceFill(['is_active' => false])->save();
        $this->getJson(self::MINE.'/'.$wo->id)->assertForbidden();
    }

    public function test_pagination_excludes_other_pic_and_validates_parameters(): void
    {
        [$first, , , $pic] = $this->assigned();
        [$second] = $this->assigned(pic: $pic);
        $this->assigned();
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE.'?page=1&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (int) $second->id)->assertJsonPath('meta.pagination.has_more', true);
        $this->getJson(self::MINE.'?page=2&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (int) $first->id)->assertJsonPath('meta.pagination.has_more', false);
        $this->getJson(self::MINE.'?page=3&per_page=1')->assertOk()->assertJsonCount(0, 'data');
        foreach (['page=0', 'per_page=101', 'page=100001', 'assignee_id=1', 'company_id=1', 'status=assigned'] as $filter) {
            $this->getJson(self::MINE.'?'.$filter)->assertUnprocessable();
        }
        $this->json('GET', self::MINE, ['page' => 1])->assertUnprocessable();
        $this->getJson(self::MINE.'/'.$first->id.'?assignee_id=1')->assertUnprocessable();
    }

    public function test_inconsistent_history_is_never_exposed_even_in_lookahead(): void
    {
        [$old, $row, , $pic] = $this->assigned();
        [$new] = $this->assigned(pic: $pic);
        DB::table('maintenance_request_transitions')->where('request_id', $row->id)->where('sequence_no', 3)
            ->update(['fingerprint' => hash('sha256', 'corrupt fixture')]);
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE.'/'.$old->id)->assertNotFound();
        $this->getJson(self::MINE.'/'.$new->id)->assertOk();
        $response = $this->getJson(self::MINE.'?per_page=1')->assertConflict();
        $this->assertStringNotContainsString($old->work_order_no, $response->getContent());
        $this->assertStringNotContainsString($new->work_order_no, $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_reads_do_not_modify_headers_ledgers_or_asset(): void
    {
        [$wo, $row, $asset, $pic] = $this->assigned();
        $before = [$wo->fresh()->getAttributes(), $row->fresh()->getAttributes(), $asset->fresh()->getAttributes(),
            $row->transitions()->get()->map->getAttributes()->all(), $wo->events()->get()->map->getAttributes()->all()];
        Sanctum::actingAs($pic);
        $this->getJson(self::MINE)->assertOk();
        $this->getJson(self::MINE.'/'.$wo->id)->assertOk();
        $this->assertSame($before, [$wo->fresh()->getAttributes(), $row->fresh()->getAttributes(), $asset->fresh()->getAttributes(),
            $row->transitions()->get()->map->getAttributes()->all(), $wo->events()->get()->map->getAttributes()->all()]);
    }
}
