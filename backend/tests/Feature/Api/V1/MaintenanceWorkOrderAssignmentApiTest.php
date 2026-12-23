<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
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

final class MaintenanceWorkOrderAssignmentApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private const ASSIGN = [...self::READ, 'maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies'];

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
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('wo_assign_'.Str::lower(Str::random(12)), 'web'));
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
        return $this->actor(['maintenance.work-orders.be-assigned']);
    }

    private function endpoint(MaintenanceWorkOrder $wo, string $operation = 'assign'): string
    {
        return self::BASE.'/'.$wo->id.'/'.$operation;
    }

    public function test_permission_definitions_do_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090015_register_maintenance_work_order_assignment_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies', 'maintenance.work-orders.be-assigned'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_assign_updates_only_status_and_appends_event_and_preserves_request(): void
    {
        [$wo, $row, $asset] = $this->converted();
        $pic = $this->pic();
        $dispatcher = $this->actor(self::ASSIGN);
        $before = $wo->fresh()->getAttributes();
        $assetBefore = $asset->fresh()->getAttributes();
        $reportBefore = $row->fresh()->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        Sanctum::actingAs($dispatcher);
        $payload = $this->payload($pic);
        $first = $this->postJson($this->endpoint($wo), $payload)->assertOk()
            ->assertJsonPath('data.from_status', 'draft')->assertJsonPath('data.to_status', 'assigned')
            ->assertJsonPath('data.assignee_id', (int) $pic->id)->assertJsonPath('data.sequence_no', 1)
            ->assertJsonPath('data.planned_at', '2027-01-05T01:30:00.000000Z')->assertJsonPath('meta.replayed', false)
            ->assertJsonMissingPath('data.reason');
        $before['status'] = 'assigned';
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($reportBefore, $row->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->get()->map->getAttributes()->all());
        $this->assertDatabaseHas('maintenance_work_order_events', [
            'work_order_id' => $wo->id, 'sequence_no' => 1, 'actor_id' => $dispatcher->id,
            'assignee_id' => $pic->id, 'reason' => $payload['reason'], 'planned_at' => '2027-01-05 01:30:00',
        ]);
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.assignee_id', (int) $pic->id)->assertJsonPath('data.sequence_no', 1);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'converted_to_work_order');
        $second = $this->postJson($this->endpoint($wo), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_reassign_vendor_preserves_previous_event_and_original_replay(): void
    {
        [$wo] = $this->converted();
        $dispatcher = $this->actor(self::ASSIGN);
        $firstPic = $this->pic();
        $secondPic = $this->pic();
        Sanctum::actingAs($dispatcher);
        $first = $this->payload($firstPic);
        $firstReceipt = $this->postJson($this->endpoint($wo), $first)->assertOk();
        $old = $wo->events()->sole()->getAttributes();
        $next = $this->payload($secondPic, 1, 'vendor');
        $receipt = $this->postJson($this->endpoint($wo, 'reassign'), $next)->assertOk()
            ->assertJsonPath('data.event_type', 'reassign')->assertJsonPath('data.sequence_no', 2);
        $this->assertSame($old, $wo->events()->where('sequence_no', 1)->sole()->getAttributes());
        $this->getJson(self::BASE.'?work_order_no='.$wo->work_order_no)->assertOk()
            ->assertJsonPath('data.0.status', 'assigned')->assertJsonPath('data.0.assignee_id', (int) $secondPic->id)
            ->assertJsonPath('data.0.execution_mode', 'vendor');
        $this->assertSame($firstReceipt->json('data'), $this->postJson($this->endpoint($wo), $first)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame($receipt->json('data'), $this->postJson($this->endpoint($wo, 'reassign'), $next)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame(2, $wo->events()->count());
    }

    public function test_missing_permission_and_guest_are_denied(): void
    {
        [$wo] = $this->converted();
        $payload = $this->payload($this->pic());
        $this->postJson($this->endpoint($wo), $payload)->assertUnauthorized();
        foreach (self::ASSIGN as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::ASSIGN, [$missing]))));
            $this->postJson($this->endpoint($wo), $payload)->assertForbidden();
        }
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_invalid_pic_inactive_or_missing_permission_is_rejected(): void
    {
        [$wo] = $this->converted();
        $inactive = $this->pic();
        $inactive->forceFill(['is_active' => false])->save();
        $roleless = User::factory()->create(['is_active' => true]);
        $roleless->givePermissionTo('maintenance.work-orders.be-assigned');
        Sanctum::actingAs($this->actor(self::ASSIGN));
        foreach ([$inactive, $this->actor([]), $roleless] as $pic) {
            $this->postJson($this->endpoint($wo), $this->payload($pic))->assertUnprocessable();
        }
        $this->postJson($this->endpoint($wo), array_replace($this->payload($inactive), ['assignee_id' => 999999999]))->assertUnprocessable();
        $this->assertSame('draft', $wo->fresh()->status);
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_strict_payload_and_offset_date_validation(): void
    {
        [$wo] = $this->converted();
        $payload = $this->payload($this->pic());
        Sanctum::actingAs($this->actor(self::ASSIGN));
        foreach (['status', 'actor_id', 'company_id', 'asset_id', 'vendor_id', 'created_at'] as $field) {
            $this->postJson($this->endpoint($wo), $payload + [$field => 1])->assertUnprocessable();
        }
        foreach ([
            ['assignee_id' => (string) $payload['assignee_id']], ['expected_sequence_no' => '0'],
            ['expected_sequence_no' => -1], ['planned_at' => '2027-01-05 08:30:00'],
            ['planned_at' => '2027-02-30T08:30:00+07:00'], ['execution_mode' => 'other'],
            ['reason' => '   '], ['idempotency_key' => 'invalid'],
        ] as $changes) {
            $this->postJson($this->endpoint($wo), array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_stale_sequence_wrong_operation_and_noop_are_conflicts(): void
    {
        [$wo] = $this->converted();
        $pic = $this->pic();
        $payload = $this->payload($pic);
        Sanctum::actingAs($this->actor(self::ASSIGN));
        $this->postJson($this->endpoint($wo, 'reassign'), $payload)->assertConflict();
        $this->postJson($this->endpoint($wo), array_replace($payload, ['expected_sequence_no' => 1]))->assertConflict();
        $this->postJson($this->endpoint($wo), $payload)->assertOk();
        $this->postJson($this->endpoint($wo), $this->payload($pic, 1))->assertConflict();
        $this->postJson($this->endpoint($wo, 'reassign'), $this->payload($this->pic(), 0))->assertConflict();
        $this->postJson($this->endpoint($wo, 'reassign'), $this->payload($pic, 1))->assertConflict();
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_replay_normalizes_offset_and_rechecks_dispatcher_not_historical_pic(): void
    {
        [$wo] = $this->converted();
        $pic = $this->pic();
        $dispatcher = $this->actor(self::ASSIGN);
        $payload = $this->payload($pic);
        Sanctum::actingAs($dispatcher);
        $first = $this->postJson($this->endpoint($wo), $payload)->assertOk();
        $pic->forceFill(['is_active' => false])->save();
        $equivalent = array_replace($payload, ['planned_at' => '2027-01-05T01:30:00+00:00', 'reason' => '  '.$payload['reason'].'  ']);
        $this->assertSame($first->json('data'), $this->postJson($this->endpoint($wo), $equivalent)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->postJson($this->endpoint($wo), array_replace($payload, ['reason' => 'Changed']))->assertConflict();
        $dispatcher->revokePermissionTo('maintenance.work-orders.assign');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo), $payload)->assertForbidden();
        Sanctum::actingAs($this->actor(self::ASSIGN));
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_asset_inactive_and_changed_owner_block_new_assignment(): void
    {
        [$wo, , $asset] = $this->converted();
        $payload = $this->payload($this->pic());
        Sanctum::actingAs($this->actor(self::ASSIGN));
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_unsupported_or_inconsistent_history_and_missing_wo_are_rejected(): void
    {
        [$wo] = $this->converted();
        $payload = $this->payload($this->pic());
        Sanctum::actingAs($this->actor(self::ASSIGN));
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'in_progress']);
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $this->postJson($this->endpoint($wo, 'reassign'), $payload)->assertConflict();
        $this->postJson(self::BASE.'/0/assign', $payload)->assertNotFound();
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_cross_work_order_event_key_conflicts_and_pic_does_not_gain_read_access(): void
    {
        [$wo] = $this->converted();
        [$other] = $this->converted();
        $pic = $this->pic();
        $payload = $this->payload($pic);
        Sanctum::actingAs($this->actor(self::ASSIGN));
        $this->postJson($this->endpoint($wo), $payload)->assertOk();
        $this->postJson($this->endpoint($other), $payload)->assertConflict();
        Sanctum::actingAs($pic);
        $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        $this->assertSame(0, $other->events()->count());
    }

    public function test_rollback_after_event_insert_and_retry(): void
    {
        [$wo] = $this->converted();
        $dispatcher = $this->actor(self::ASSIGN);
        $payload = $this->payload($this->pic());
        $events = MaintenanceWorkOrderEvent::getEventDispatcher();
        MaintenanceWorkOrderEvent::setEventDispatcher(clone $events);
        MaintenanceWorkOrderEvent::created(static function (): void {
            throw new RuntimeException('Synthetic assignment failure');
        });
        try {
            try {
                app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'assign', $payload, $dispatcher);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic assignment failure', $exception->getMessage());
            }
        } finally {
            MaintenanceWorkOrderEvent::setEventDispatcher($events);
        }
        $this->assertSame('draft', $wo->fresh()->status);
        $this->assertSame(0, $wo->events()->count());
        Sanctum::actingAs($dispatcher);
        $this->postJson($this->endpoint($wo), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
        $this->assertSame('assigned', $wo->fresh()->status);
        $this->assertSame(1, $wo->events()->count());
    }
}
