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

final class MaintenanceActivityHistoryApiTest extends TestCase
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
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('activity_history_'.Str::lower(Str::random(12)), 'web'));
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
        return $this->actor(self::EXECUTE);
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

    public function test_permission_migration_does_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090022_register_maintenance_activity_history_permissions.php');
        $migration->up();
        foreach (['maintenance.requests.view-history', 'maintenance.work-orders.view-history'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_request_history_orders_events_and_hides_work_order_link_without_read_scope(): void
    {
        [$wo, $row, $asset, $owner] = $this->converted();
        Sanctum::actingAs($this->actor(self::REQUEST_AUDIT));
        $response = $this->getJson($this->url($row, 'history'))->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.subject.initial_status', 'requested')
            ->assertJsonPath('meta.subject.created_by', (int) $owner->id)
            ->assertJsonPath('meta.subject.status', 'converted_to_work_order')
            ->assertJsonPath('meta.subject.sequence_no', 3)
            ->assertJsonPath('data.0.sequence_no', 1)
            ->assertJsonPath('data.0.from_status', 'requested')
            ->assertJsonPath('data.0.reviewed_asset_id', (int) $asset->id)
            ->assertJsonPath('data.1.to_status', 'approved')
            ->assertJsonPath('data.2.to_status', 'converted_to_work_order')
            ->assertJsonPath('data.2.work_order_id', null)
            ->assertJsonPath('data.2.reason', 'Technical work required');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach ($row->transitions()->get() as $event) {
            $this->assertStringNotContainsString($event->idempotency_key, $response->getContent());
            $this->assertStringNotContainsString($event->fingerprint, $response->getContent());
        }
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::READ]));
        $this->getJson($this->url($row, 'history'))->assertOk()->assertJsonPath('data.2.work_order_id', (int) $wo->id);
    }

    public function test_work_order_history_preserves_every_completion_attempt_and_actor(): void
    {
        [$wo, $row, , $pic] = $this->completed();
        $verifier = $this->actor(self::VERIFY);
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'return_for_rework', $this->verification(), $verifier);
        $second = array_replace($this->executionPayload(4, true), ['work_result' => 'Second result']);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $second, $pic);
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $this->verification(5), $verifier);
        Sanctum::actingAs($this->actor(self::WO_AUDIT));
        $response = $this->getJson($this->endpoint($wo, 'history'))->assertOk()
            ->assertJsonCount(6, 'data')->assertJsonPath('meta.subject.status', 'closed')
            ->assertJsonPath('meta.subject.request_id', (int) $row->id)
            ->assertJsonPath('data.0.assignee_id', (int) $pic->id)
            ->assertJsonPath('data.0.planned_at', '2027-01-05T01:30:00.000000Z')
            ->assertJsonPath('data.2.actor_id', (int) $pic->id)
            ->assertJsonPath('data.2.work_result', 'Functional test successful')
            ->assertJsonPath('data.3.event_type', 'return_for_rework')
            ->assertJsonPath('data.3.actor_id', (int) $verifier->id)
            ->assertJsonPath('data.4.work_result', 'Second result')
            ->assertJsonPath('data.5.to_status', 'closed');
        foreach ($wo->events()->get() as $event) {
            $this->assertStringNotContainsString($event->idempotency_key, $response->getContent());
            $this->assertStringNotContainsString($event->fingerprint, $response->getContent());
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_guest_and_each_missing_permission_are_denied(): void
    {
        [$wo, $row] = $this->converted();
        foreach ([[$this->url($row, 'history'), self::REQUEST_AUDIT], [$this->endpoint($wo, 'history'), self::WO_AUDIT]] as [$url, $permissions]) {
            // Separate unauthenticated checks below; no stale Sanctum actor.
            foreach ($permissions as $missing) {
                Sanctum::actingAs($this->actor(array_values(array_diff($permissions, [$missing]))));
                $this->getJson($url)->assertForbidden();
            }
        }
    }

    public function test_unauthenticated_and_missing_record(): void
    {
        [$wo, $row] = $this->converted();
        $this->getJson($this->url($row, 'history'))->assertUnauthorized();
        $this->getJson($this->endpoint($wo, 'history'))->assertUnauthorized();
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]));
        $this->getJson('/api/v1/maintenance/requests/0/history')->assertNotFound();
        $this->getJson(self::BASE.'/0/history')->assertNotFound();
    }

    public function test_own_request_creator_and_pic_do_not_gain_audit_authority(): void
    {
        [$wo, $row, , $owner, $creator] = $this->converted();
        foreach ([$owner, $creator] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($this->url($row, 'history'))->assertForbidden();
            $this->getJson($this->endpoint($wo, 'history'))->assertForbidden();
        }
        [$assigned, , , $pic] = $this->assigned();
        Sanctum::actingAs($pic);
        $this->getJson($this->endpoint($assigned, 'history'))->assertForbidden();
        $ownOnly = $this->actor(['maintenance.requests.view', 'maintenance.requests.view-history']);
        Sanctum::actingAs($ownOnly);
        $this->getJson($this->url($row, 'history'))->assertForbidden();
    }

    public function test_revocation_and_inactive_account_are_rechecked(): void
    {
        [$wo, $row] = $this->converted();
        $actor = $this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]);
        Sanctum::actingAs($actor);
        $this->getJson($this->endpoint($wo, 'history'))->assertOk();
        $actor->revokePermissionTo('maintenance.work-orders.view-history');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson($this->endpoint($wo, 'history'))->assertForbidden();
        $this->getJson($this->url($row, 'history'))->assertOk();
        $actor->forceFill(['is_active' => false])->save();
        $this->getJson($this->url($row, 'history'))->assertForbidden();
    }

    public function test_pagination_and_strict_parameters(): void
    {
        [$wo, $row] = $this->completed();
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]));
        foreach ([$this->url($row, 'history'), $this->endpoint($wo, 'history')] as $url) {
            $this->getJson($url.'?page=2&per_page=1')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.sequence_no', 2)->assertJsonPath('meta.pagination.total', 3)
                ->assertJsonPath('meta.pagination.current_page', 2);
            foreach (['page=0', 'per_page=101', 'page=100001', 'actor_id=1', 'status=closed'] as $filter) {
                $this->getJson($url.'?'.$filter)->assertUnprocessable();
            }
            $this->json('GET', $url, ['page' => 1])->assertUnprocessable();
        }
    }

    public function test_empty_history_returns_initial_state_without_fabricated_event(): void
    {
        [$row] = $this->fixture('requested');
        [$wo] = $this->converted();
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]));
        $this->getJson($this->url($row, 'history'))->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.subject.status', 'requested')->assertJsonPath('meta.subject.sequence_no', 0)
            ->assertJsonPath('meta.pagination.total', 0);
        $this->getJson($this->endpoint($wo, 'history'))->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.subject.status', 'draft')->assertJsonPath('meta.subject.sequence_no', 0);
    }

    public function test_cancelled_predecessor_is_readable_and_reads_do_not_mutate(): void
    {
        [$wo, $row, $asset] = $this->converted();
        app(CancelMaintenanceWorkOrder::class)->execute((string) $wo->id, $this->cancellation(), $this->actor(self::CANCEL));
        $next = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $this->replacement(), $this->actor(self::CONVERT))['work_order'];
        $before = [$wo->fresh()->getAttributes(), $row->fresh()->getAttributes(), $asset->fresh()->getAttributes(),
            $row->transitions()->get()->map->getAttributes()->all(), $wo->events()->get()->map->getAttributes()->all()];
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]));
        $this->getJson($this->url($row, 'history'))->assertOk()->assertJsonPath('data.3.to_status', 'approved')
            ->assertJsonPath('data.3.work_order_id', (int) $wo->id)->assertJsonPath('data.4.work_order_id', (int) $next->id);
        $this->getJson($this->endpoint($wo, 'history'))->assertOk()->assertJsonPath('data.0.event_type', 'cancel')
            ->assertJsonPath('meta.subject.status', 'cancelled');
        $this->assertSame($before, [$wo->fresh()->getAttributes(), $row->fresh()->getAttributes(), $asset->fresh()->getAttributes(),
            $row->transitions()->get()->map->getAttributes()->all(), $wo->events()->get()->map->getAttributes()->all()]);
    }

    public function test_inconsistent_history_rejects_entire_response_without_event_details(): void
    {
        [$wo, $row] = $this->completed();
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        Sanctum::actingAs($this->actor([...self::REQUEST_AUDIT, ...self::WO_AUDIT]));
        foreach ([$this->url($row, 'history'), $this->endpoint($wo, 'history')] as $url) {
            $response = $this->getJson($url)->assertConflict();
            $this->assertStringNotContainsString('Functional test successful', $response->getContent());
            $this->assertStringNotContainsString('Technical work required', $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }
}
