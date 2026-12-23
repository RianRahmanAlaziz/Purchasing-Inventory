<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Item\Models\Item;
use App\Domain\Transfer\Actions\TransferWorkflow;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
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

final class MaintenanceWorkOrderExecutionApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private const ASSIGN = [...self::READ, 'maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies'];

    private const EXECUTE = ['maintenance.work-orders.be-assigned', 'maintenance.work-orders.execute-all-companies',
        'maintenance.work-orders.start', 'maintenance.work-orders.complete'];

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
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('wo_execute_'.Str::lower(Str::random(12)), 'web'));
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

    public function test_permission_definitions_do_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090017_register_maintenance_work_order_execution_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.start', 'maintenance.work-orders.complete', 'maintenance.work-orders.execute-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_start_complete_are_atomic_and_preserve_request_and_asset(): void
    {
        [$wo, $row, $asset, $pic] = $this->assigned();
        $before = $wo->fresh()->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        $report = $row->fresh()->getAttributes();
        $assetBefore = $asset->fresh()->getAttributes();
        $assignment = $wo->events()->sole()->getAttributes();
        Sanctum::actingAs($pic);
        $start = $this->executionPayload();
        $first = $this->postJson($this->endpoint($wo), $start)->assertOk()
            ->assertJsonPath('data.to_status', 'in_progress')->assertJsonPath('data.sequence_no', 2)
            ->assertJsonPath('meta.replayed', false);
        $this->assertSame('in_progress', $wo->fresh()->status);
        $done = $this->executionPayload(2, true);
        $second = $this->postJson($this->endpoint($wo, 'complete'), $done)->assertOk()
            ->assertJsonPath('data.to_status', 'completed')->assertJsonPath('data.sequence_no', 3)
            ->assertJsonMissingPath('data.actual_work')->assertJsonMissingPath('data.work_result');
        $before['status'] = 'completed';
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->get()->map->getAttributes()->all());
        $this->assertSame($report, $row->fresh()->getAttributes());
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($assignment, $wo->events()->where('sequence_no', 1)->sole()->getAttributes());
        $this->assertDatabaseHas('maintenance_work_order_events', [
            'work_order_id' => $wo->id, 'sequence_no' => 3, 'actor_id' => $pic->id,
            'actual_work' => $done['actual_work'], 'work_result' => $done['work_result'],
        ]);
        $this->assertSame($first->json('data'), $this->postJson($this->endpoint($wo), $start)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame($second->json('data'), $this->postJson($this->endpoint($wo, 'complete'), $done)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame(3, $wo->events()->count());

        Sanctum::actingAs($this->actor(self::READ));
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.started_at', $first->json('data.created_at'))
            ->assertJsonPath('data.last_completed_at', $second->json('data.created_at'))
            ->assertJsonPath('data.last_actual_work', $done['actual_work'])
            ->assertJsonPath('data.last_work_result', $done['work_result'])
            ->assertJsonPath('data.completion_count', 1);
        $this->getJson(self::BASE.'?work_order_no='.$wo->work_order_no)->assertOk()
            ->assertJsonPath('data.0.status', 'completed')->assertJsonMissingPath('data.0.last_actual_work')
            ->assertJsonMissingPath('data.0.last_work_result');
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()
            ->assertJsonPath('data.status', 'converted_to_work_order');
    }

    public function test_vendor_execution_uses_internal_pic_without_global_read(): void
    {
        [$wo, , , $pic] = $this->assigned('vendor');
        $this->startAs($wo, $pic);
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(2, true))->assertOk();
        $this->getJson(self::BASE)->assertForbidden();
        $this->getJson(self::BASE.'/'.$wo->id)->assertForbidden();
        $this->assertSame('completed', $wo->fresh()->status);
    }

    public function test_guest_nonpic_and_unassigned_orders_are_denied(): void
    {
        [$wo, , , $pic] = $this->assigned();
        $payload = $this->executionPayload();
        $this->postJson($this->endpoint($wo), $payload)->assertUnauthorized();
        Sanctum::actingAs($this->pic());
        $this->postJson($this->endpoint($wo), $payload)->assertForbidden();
        Sanctum::actingAs($this->actor(self::ASSIGN));
        $this->postJson($this->endpoint($wo), $payload)->assertForbidden();
        [$draft] = $this->converted();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($draft), $payload)->assertForbidden();
        $this->postJson(self::BASE.'/0/start', $payload)->assertNotFound();
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_start_and_complete_permissions_are_independent_and_rechecked(): void
    {
        $pic = $this->actor(['maintenance.work-orders.be-assigned', 'maintenance.work-orders.execute-all-companies',
            'maintenance.work-orders.start']);
        [$wo] = $this->assigned(pic: $pic);
        $this->startAs($wo, $pic);
        $done = $this->executionPayload(2, true);
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertForbidden();
        $pic->givePermissionTo('maintenance.work-orders.complete');
        $pic->revokePermissionTo('maintenance.work-orders.execute-all-companies');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertForbidden();
        $pic->givePermissionTo('maintenance.work-orders.execute-all-companies');
        $pic->revokePermissionTo('maintenance.work-orders.be-assigned');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertForbidden();
        $pic->givePermissionTo('maintenance.work-orders.be-assigned');
        $pic->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertForbidden();
        $this->assertSame('in_progress', $wo->fresh()->status);
        $this->assertSame(2, $wo->events()->count());
    }

    public function test_reassignment_revokes_old_pic_execution_and_requires_latest_sequence(): void
    {
        [$wo, , , $old, $dispatcher] = $this->assigned();
        $new = $this->pic();
        app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'reassign', $this->payload($new, 1), $dispatcher);
        Sanctum::actingAs($old);
        $this->postJson($this->endpoint($wo), $this->executionPayload(2))->assertForbidden();
        Sanctum::actingAs($new);
        $this->postJson($this->endpoint($wo), $this->executionPayload(1))->assertConflict();
        $this->postJson($this->endpoint($wo), $this->executionPayload(2))->assertOk();
        Sanctum::actingAs($dispatcher);
        $this->postJson($this->endpoint($wo, 'reassign'), $this->payload($old, 3))->assertConflict();
        $this->assertSame(3, $wo->events()->count());
    }

    public function test_wrong_state_and_duplicate_new_operations_are_conflicts(): void
    {
        [$wo, , , $pic] = $this->assigned();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(1, true))->assertConflict();
        $this->startAs($wo, $pic);
        $this->postJson($this->endpoint($wo), $this->executionPayload(2))->assertConflict();
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(1, true))->assertConflict();
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(2, true))->assertOk();
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(3, true))->assertConflict();
        $this->assertSame(3, $wo->events()->count());
    }

    public function test_payload_rejects_spoofing_and_requires_completion_details(): void
    {
        [$wo, , , $pic] = $this->assigned();
        Sanctum::actingAs($pic);
        $payload = $this->executionPayload();
        foreach (['actor_id', 'assignee_id', 'status', 'started_at', 'created_at', 'company_id', 'actual_work', 'work_result'] as $field) {
            $this->postJson($this->endpoint($wo), $payload + [$field => 'fake'])->assertUnprocessable();
        }
        foreach ([['expected_sequence_no' => '1'], ['reason' => ' '], ['idempotency_key' => 'bad']] as $changes) {
            $this->postJson($this->endpoint($wo), array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->startAs($wo, $pic);
        $done = $this->executionPayload(2, true);
        foreach (['actual_work', 'work_result'] as $field) {
            $this->postJson($this->endpoint($wo, 'complete'), array_diff_key($done, [$field => true]))->assertUnprocessable();
            $this->postJson($this->endpoint($wo, 'complete'), array_replace($done, [$field => '  ']))->assertUnprocessable();
        }
        $this->postJson($this->endpoint($wo, 'complete'), $done + ['completed_at' => '2026-01-01'])->assertUnprocessable();
        $this->postJson($this->endpoint($wo, 'complete'), $done + ['evidence_id' => 1])->assertUnprocessable();
        $this->assertSame(2, $wo->events()->count());
    }

    public function test_replay_conflicts_and_revocation_and_asset_history(): void
    {
        [$wo, , $asset, $pic] = $this->assigned();
        $start = $this->startAs($wo, $pic);
        $done = $this->executionPayload(2, true);
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertOk();
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo), $start)->assertOk()->assertJsonPath('meta.replayed', true);
        foreach (['actual_work', 'work_result', 'reason'] as $field) {
            $this->postJson($this->endpoint($wo, 'complete'), array_replace($done, [$field => 'Changed']))->assertConflict();
        }
        $trimmed = array_replace($done, ['actual_work' => '  '.$done['actual_work'].'  ']);
        $this->postJson($this->endpoint($wo, 'complete'), $trimmed)->assertOk()->assertJsonPath('meta.replayed', true);
        $pic->revokePermissionTo('maintenance.work-orders.complete');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo, 'complete'), $done)->assertForbidden();
        $this->assertSame(3, $wo->events()->count());
    }

    public function test_asset_inactive_and_changed_owner_block_new_execution(): void
    {
        [$wo, , $asset, $pic] = $this->assigned();
        $payload = $this->executionPayload();
        Sanctum::actingAs($pic);
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_cross_order_key_conflicts_and_corrupt_history_fails_closed(): void
    {
        [$wo, , , $pic] = $this->assigned();
        [$other] = $this->assigned(pic: $pic);
        $payload = $this->startAs($wo, $pic);
        $this->postJson($this->endpoint($other), $payload)->assertConflict();
        $key = $other->events()->sole()->idempotency_key;
        $this->postJson($this->endpoint($other), array_replace($payload, ['idempotency_key' => $key]))->assertConflict();
        DB::table('maintenance_work_orders')->where('id', $other->id)->update(['status' => 'completed']);
        $this->postJson($this->endpoint($other), $this->executionPayload())->assertForbidden();
        $this->assertSame(1, $other->events()->count());
    }

    public function test_rollback_after_event_insert_for_start_and_complete(): void
    {
        [$wo, , , $pic] = $this->assigned();
        foreach (['start' => 'assigned', 'complete' => 'in_progress'] as $operation => $before) {
            $count = $wo->events()->count();
            $payload = $this->executionPayload($count, $operation === 'complete');
            $dispatcher = MaintenanceWorkOrderEvent::getEventDispatcher();
            MaintenanceWorkOrderEvent::setEventDispatcher(clone $dispatcher);
            MaintenanceWorkOrderEvent::created(static function (): void {
                throw new RuntimeException('Synthetic execution failure');
            });
            try {
                try {
                    app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, $operation, $payload, $pic);
                    $this->fail('Expected synthetic failure.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('Synthetic execution failure', $exception->getMessage());
                }
            } finally {
                MaintenanceWorkOrderEvent::setEventDispatcher($dispatcher);
            }
            $this->assertSame($before, $wo->fresh()->status);
            $this->assertSame($count, $wo->events()->count());
            Sanctum::actingAs($pic);
            $this->postJson($this->endpoint($wo, $operation), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
        }
        $this->assertSame('completed', $wo->fresh()->status);
        $this->assertSame(3, $wo->events()->count());
    }

    private function sentLinkedTransfer(MaintenanceAsset $asset, User $actor): array
    {
        $actor->givePermissionTo(['inventory.transfer.create', 'inventory.transfer.send', 'inventory.transfer.receive']);
        $destination = Company::query()->create(['name' => 'PT WO Transfer '.Str::random(12)]);
        $category = Category::query()->create(['code' => 'WT-'.Str::random(8), 'name' => 'WO transfer', 'is_active' => true]);
        $item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'WT-'.Str::random(12), 'name' => 'WO transfer asset',
            'unit' => 'pcs', 'item_type' => 'office_asset', 'minimum_stock' => '0.000', 'is_active' => true,
        ]);
        app(InventoryLedger::class)->change($item, (int) $asset->company_id, 1000, $actor->id, 'adjustment',
            ['operation_key' => 'test:'.Str::uuid()], 'WO transfer balance');
        app(AssetWorkflow::class)->registerUnits($item, (int) $asset->company_id, 1, $actor->id,
            ['source_type' => 'test_stock', 'source_id' => $item->id]);
        $unit = OfficeAsset::query()->where('item_id', $item->id)->sole();
        $asset->forceFill(['office_asset_id' => $unit->id, 'item_id' => $item->id, 'asset_code' => $unit->asset_code])->save();
        $work = app(TransferWorkflow::class);
        $transfer = $work->save([
            'from_company_id' => $asset->company_id, 'to_company_id' => $destination->id,
            'items' => [['item_id' => $item->id, 'quantity' => '1.000', 'asset_ids' => [$unit->id]]],
        ], $actor);
        $work->send($transfer, $actor);

        return [$transfer->refresh(), $unit, $destination];
    }

    public function test_enabled_guard_blocks_work_order_conversion_until_transfer_received(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$row, $asset, , , , $payload] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        [$transfer, $unit, $destination] = $this->sentLinkedTransfer($asset, $creator);
        $before = $row->transitions()->count();
        Sanctum::actingAs($creator);

        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertDatabaseMissing('maintenance_work_orders', ['request_id' => $row->id]);
        $this->assertSame($before, $row->transitions()->count());
        $this->assertSame('in_transit', $unit->fresh()->status);

        app(TransferWorkflow::class)->receive($transfer, $creator);
        $this->postJson($this->url($row), $payload)->assertCreated();
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame(1, MaintenanceWorkOrder::query()->where('request_id', $row->id)->count());
        $this->assertSame((int) $asset->company_id, (int) $asset->fresh()->company_id);
        $this->assertSame((int) $destination->id, (int) $unit->fresh()->company_id);
    }

    public function test_enabled_guard_blocks_work_order_start_during_legacy_transfer_but_allows_recovery(): void
    {
        config(['asset_integration.conflict_guard_enabled' => false]);
        [$wo, , $asset, $pic, $dispatcher] = $this->assigned();
        // Simulate an existing transfer created before reciprocal protection is enabled.
        [$transfer, $unit] = $this->sentLinkedTransfer($asset, $dispatcher);
        config(['asset_integration.conflict_guard_enabled' => true]);
        Sanctum::actingAs($pic);
        $payload = $this->executionPayload();

        $this->postJson($this->endpoint($wo), $payload)->assertConflict();
        $this->assertSame('assigned', $wo->fresh()->status);
        $this->assertSame(1, $wo->events()->count());
        $this->assertSame('in_transit', $unit->fresh()->status);

        app(TransferWorkflow::class)->receive($transfer, $dispatcher);
        $this->postJson($this->endpoint($wo), $payload)->assertOk()->assertJsonPath('data.to_status', 'in_progress');
        $this->postJson($this->endpoint($wo), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame('in_progress', $wo->fresh()->status);
        $this->assertSame(2, $wo->events()->count());
        $this->assertSame('available', $unit->fresh()->status);
    }
}
