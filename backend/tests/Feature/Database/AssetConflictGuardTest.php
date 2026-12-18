<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Actions\DecideMaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class AssetConflictGuardTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(AssetTransactionCoordinator::class)->acquire();
    }

    public function test_legacy_asset_without_activity_or_with_requested_loan_is_allowed(): void
    {
        $f = $this->fixture();
        $guard = app(AssetConflictGuard::class);
        $guard->assertNoOpenActivity($f[0]->id);
        $guard->assertLoanInventoryAllowed($f[0]->id);
        $guard->assertWorkOrderInventoryAllowed($f[0]->id);
        $loan = $this->loan($f);
        $guard->assertNoOpenActivity($f[0]->id);
        $this->assertSame('requested', $loan->fresh()->status);
        $this->assertSame(0, $loan->events()->count());
    }

    public function test_approved_loan_blocks_outbound_activity(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3]);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    public function test_cancelled_approval_no_longer_blocks_activity(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3]);
        $this->event($loan, $f[3], [
            'sequence_no' => 2,
            'event_type' => 'cancel',
            'from_status' => 'approved',
            'to_status' => 'cancelled',
        ]);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'cancelled']);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
        $this->assertSame(2, $loan->events()->count());
    }

    public function test_inconsistent_loan_header_fails_closed(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'cancelled']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    private function draftWorkOrder(array $f): MaintenanceWorkOrder
    {
        $row = new MaintenanceWorkOrder;
        $row->forceFill([
            'work_order_no' => 'WO-'.Str::ulid(),
            'request_id' => null,
            'asset_id' => $f[0]->id,
            'company_id' => $f[1]->id,
            'work_type' => 'inspection',
            'status' => 'draft',
            'scope_description' => 'Synthetic inspection',
            'created_by' => $f[3]->id,
            'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid()),
        ])->save();

        return $row;
    }

    public function test_draft_work_order_blocks_outbound_activity(): void
    {
        $f = $this->fixture();
        $this->draftWorkOrder($f);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    public function test_inconsistent_closed_work_order_fails_closed(): void
    {
        $f = $this->fixture();
        $wo = $this->draftWorkOrder($f);
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    private function linkedFixture(): array
    {
        $f = $this->fixture();
        $category = Category::query()->create(['code' => 'G-'.Str::random(8), 'name' => 'Guard fixture', 'is_active' => true]);
        $item = Item::query()->create([
            'category_id' => $category->id,
            'sku' => 'G-'.Str::random(12),
            'name' => 'Guard asset',
            'unit' => 'pcs',
            'item_type' => 'office_asset',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);
        app(InventoryLedger::class)->change(
            $item,
            $f[1]->id,
            1000,
            $f[3]->id,
            'adjustment',
            ['operation_key' => 'test:'.Str::uuid()],
            'Synthetic balance'
        );
        app(AssetWorkflow::class)->registerUnits(
            $item,
            $f[1]->id,
            1,
            $f[3]->id,
            ['source_type' => 'test_stock', 'source_id' => $item->id]
        );
        $unit = OfficeAsset::query()->where('item_id', $item->id)->sole();
        $f[0]->forceFill(['office_asset_id' => $unit->id, 'item_id' => $item->id, 'asset_code' => $unit->asset_code])->save();

        return [$f, $unit];
    }

    public function test_linked_available_asset_allows_loan_and_work_order(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $guard = app(AssetConflictGuard::class);
        $guard->assertOutboundAllowed($unit->id);
        $guard->assertLoanInventoryAllowed($f[0]->id);
        $guard->assertWorkOrderInventoryAllowed($f[0]->id);
        $this->assertSame('available', $unit->fresh()->status);
    }

    public function test_linked_asset_with_open_work_order_blocks_outbound(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $this->draftWorkOrder($f);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertOutboundAllowed($unit->id);
    }

    public function test_cross_company_location_blocks_loan_without_changing_owner(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $other = Company::query()->create(['name' => 'PT Guard Destination '.Str::random(8)]);
        // Synthetic projection for guard isolation; not a real transfer.
        $unit->update(['company_id' => $other->id]);
        try {
            app(AssetConflictGuard::class)->assertLoanInventoryAllowed($f[0]->id);
            $this->fail('Expected location conflict.');
        } catch (StockConflictException $e) {
            $this->assertSame((int) $f[1]->id, (int) $f[0]->fresh()->company_id);
            $this->assertSame((int) $other->id, (int) $unit->fresh()->company_id);
        }
    }

    public function test_transit_blocks_work_order(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $unit->update(['status' => 'in_transit']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertWorkOrderInventoryAllowed($f[0]->id);
    }

    public function test_damaged_asset_allows_work_order_but_not_loan(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $unit->update(['status' => 'damaged', 'condition' => 'damaged']);
        $guard = app(AssetConflictGuard::class);
        $guard->assertWorkOrderInventoryAllowed($f[0]->id);
        $this->expectException(StockConflictException::class);
        $guard->assertLoanInventoryAllowed($f[0]->id);
    }

    public function test_outbound_rejects_inconsistent_linked_identity(): void
    {
        [$f, $unit] = $this->linkedFixture();
        $f[0]->forceFill(['asset_code' => 'MISMATCH-'.Str::random(12)])->save();
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertOutboundAllowed($unit->id);
    }

    public function test_enabled_assignment_rejects_approved_loan_without_mutation(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$f, $unit] = $this->linkedFixture();
        $actor = $f[3];
        $actor->givePermissionTo(Permission::findOrCreate('assets.manage', 'web'));
        $loan = $this->loan($f);
        $this->event($loan, $actor);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $key = (string) Str::uuid();
        $before = $unit->events()->count();

        try {
            app(AssetWorkflow::class)->transition($unit, $actor, 'assign', [
                'operation_key' => $key,
                'holder_name' => 'Test holder',
            ]);
            $this->fail('Expected approved loan conflict.');
        } catch (StockConflictException $e) {
            $this->assertStringContainsString('peminjaman', $e->getMessage());
        }

        $this->assertSame('available', $unit->fresh()->status);
        $this->assertNull($unit->fresh()->holder_name);
        $this->assertSame($before, $unit->events()->count());
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->assertDatabaseMissing('stock_movements', ['operation_key' => 'asset:'.$key]);
    }

    public function test_enabled_reassignment_blocks_open_work_order_but_original_assignment_replays(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$f, $unit] = $this->linkedFixture();
        $actor = $f[3];
        $actor->givePermissionTo(Permission::findOrCreate('assets.manage', 'web'));
        $workflow = app(AssetWorkflow::class);
        $assignment = ['operation_key' => (string) Str::uuid(), 'holder_name' => 'Original holder'];
        $workflow->transition($unit, $actor, 'assign', $assignment);
        $this->draftWorkOrder($f);
        $before = $unit->events()->count();
        $workflow->transition($unit->fresh(), $actor, 'assign', $assignment);

        try {
            $workflow->transition($unit->fresh(), $actor, 'reassign', [
                'operation_key' => (string) Str::uuid(),
                'holder_name' => 'New holder',
            ]);
            $this->fail('Expected open work order conflict.');
        } catch (StockConflictException $e) {
            $this->assertStringContainsString('Work Order', $e->getMessage());
        }

        $this->assertSame('in_use', $unit->fresh()->status);
        $this->assertSame('Original holder', $unit->fresh()->holder_name);
        $this->assertSame($before, $unit->events()->count());
        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
    }

    private function authenticateOperator(User $actor, array $permissions): void
    {
        $role = Role::findOrCreate('asset_guard_test_'.Str::random(12), 'web');
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $actor->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($actor, ['*']);
    }

    public function test_enabled_transfer_api_rejects_approved_loan_and_retries_after_cancellation(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$f, $unit] = $this->linkedFixture();
        $actor = $f[3];
        $this->authenticateOperator($actor, [
            'inventory.transfer.view', 'inventory.transfer.create',
            'inventory.transfer.send', 'inventory.transfer.receive',
        ]);
        $destination = Company::query()->create(['name' => 'PT Guard Transfer '.Str::random(8)]);
        $loan = $this->loan($f);
        $this->event($loan, $actor);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $id = $this->postJson('/api/v1/inventory-transfers', [
            'from_company_id' => $f[1]->id,
            'to_company_id' => $destination->id,
            'items' => [['item_id' => $unit->item_id, 'quantity' => '1.000', 'asset_ids' => [$unit->id]]],
        ])->assertCreated()->json('data.id');

        $before = $unit->events()->count();
        $this->postJson('/api/v1/inventory-transfers/'.$id.'/send')->assertConflict();
        $this->assertDatabaseHas('inventory_transfers', ['id' => $id, 'status' => 'draft', 'sent_at' => null]);
        $this->assertSame('available', $unit->fresh()->status);
        $this->assertSame($before, $unit->events()->count());
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $destination->id));
        $this->assertDatabaseMissing('stock_movements', ['item_id' => $unit->item_id, 'movement_type' => 'transfer_out']);

        $this->event($loan, $actor, ['sequence_no' => 2, 'event_type' => 'cancel',
            'from_status' => 'approved', 'to_status' => 'cancelled']);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'cancelled']);
        $this->postJson('/api/v1/inventory-transfers/'.$id.'/send')->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson('/api/v1/inventory-transfers/'.$id.'/send')->assertOk();
        $this->assertSame('in_transit', $unit->fresh()->status);
        $this->postJson('/api/v1/inventory-transfers/'.$id.'/receive')->assertOk()->assertJsonPath('data.status', 'received');
        $this->postJson('/api/v1/inventory-transfers/'.$id.'/receive')->assertOk();

        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $destination->id));
        $this->assertSame((int) $f[1]->id, (int) $f[0]->fresh()->company_id);
        $this->assertSame((int) $destination->id, (int) $unit->fresh()->company_id);
        $this->assertSame('available', $unit->fresh()->status);
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $unit->item_id)->where('movement_type', 'transfer_out')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $unit->item_id)->where('movement_type', 'transfer_in')->count());
    }

    public function test_enabled_distribution_api_rolls_back_on_work_order_conflict(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$f, $unit] = $this->linkedFixture();
        $actor = $f[3];
        $this->authenticateOperator($actor, ['distribution.create', 'distribution.send', 'distribution.view']);
        $this->draftWorkOrder($f);
        $key = (string) Str::uuid();
        $before = $unit->events()->count();

        $this->postJson('/api/v1/distributions', [
            'company_id' => $f[1]->id,
            'recipient_name' => 'Test recipient',
            'purpose' => 'Distribution with conflicting work order',
            'items' => [['item_id' => $unit->item_id, 'quantity' => '1.000', 'asset_ids' => [$unit->id]]],
        ], ['Idempotency-Key' => $key])->assertConflict();

        $this->assertDatabaseMissing('distributions', ['creation_key' => $key]);
        $this->assertDatabaseMissing('distribution_items', ['item_id' => $unit->item_id]);
        $this->assertDatabaseMissing('stock_movements', ['item_id' => $unit->item_id, 'movement_type' => 'distribution_out']);
        $this->assertSame('available', $unit->fresh()->status);
        $this->assertNull($unit->fresh()->holder_name);
        $this->assertSame($before, $unit->events()->count());
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
    }

    public function test_enabled_distribution_replays_successful_creation_after_new_work_order(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        [$f, $unit] = $this->linkedFixture();
        $this->authenticateOperator($f[3], ['distribution.create', 'distribution.send', 'distribution.view']);
        $key = (string) Str::uuid();
        $payload = [
            'company_id' => $f[1]->id,
            'recipient_name' => 'Test recipient',
            'purpose' => 'Distribution before work order',
            'items' => [['item_id' => $unit->item_id, 'quantity' => '1.000', 'asset_ids' => [$unit->id]]],
        ];
        $id = $this->postJson('/api/v1/distributions', $payload, ['Idempotency-Key' => $key])
            ->assertCreated()->assertJsonPath('data.status', 'completed')->json('data.id');
        $before = $unit->events()->count();
        $this->draftWorkOrder($f);

        $this->postJson('/api/v1/distributions', $payload, ['Idempotency-Key' => $key])
            ->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, DB::table('distributions')->where('creation_key', $key)->count());
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $unit->item_id)->where('movement_type', 'distribution_out')->count());
        $this->assertSame('in_use', $unit->fresh()->status);
        $this->assertSame($before, $unit->events()->count());
        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
    }

    public function test_enabled_return_remains_available_with_open_work_order(): void
    {
        config([
            'asset_integration.conflict_guard_enabled' => true,
        ]);

        [$f, $unit] = $this->linkedFixture();

        $actor = $f[3];

        $actor->givePermissionTo(
            Permission::findOrCreate(
                'assets.manage',
                'web'
            )
        );

        $workflow = app(AssetWorkflow::class);

        $workflow->transition($unit, $actor, 'assign', [
            'operation_key' => (string) Str::uuid(),
            'holder_name' => 'Original holder',
        ]);

        $this->draftWorkOrder($f);

        $this->assertSame(
            'in_use',
            $unit->fresh()->status
        );

        $before = $unit->events()->count();

        $payload = [
            'operation_key' => (string) Str::uuid(),
            'condition' => 'good',
        ];

        $workflow->transition(
            $unit->fresh(),
            $actor,
            'return',
            $payload
        );

        $this->assertSame(
            'available',
            $unit->fresh()->status
        );

        $this->assertNull($unit->fresh()->holder_name);

        $this->assertSame(
            1000,
            app(InventoryLedger::class)->balance(
                $unit->item,
                $f[1]->id
            )
        );

        $this->assertSame(
            $before + 1,
            $unit->events()->count()
        );

        // Replay tidak boleh menambah stok atau event kembali.
        $workflow->transition(
            $unit->fresh(),
            $actor,
            'return',
            $payload
        );

        $this->assertSame(
            1000,
            app(InventoryLedger::class)->balance(
                $unit->item,
                $f[1]->id
            )
        );

        $this->assertSame(
            $before + 1,
            $unit->events()->count()
        );
    }

    public function test_enabled_assignment_blocks_subsequent_vehicle_loan(): void
    {
        config([
            'asset_integration.conflict_guard_enabled' => true,
        ]);

        [$f, $unit] = $this->linkedFixture();

        $actor = $f[3];

        $actor->givePermissionTo(
            Permission::findOrCreate(
                'assets.manage',
                'web'
            )
        );

        app(AssetWorkflow::class)->transition(
            $unit,
            $actor,
            'assign',
            [
                'operation_key' => (string) Str::uuid(),
                'holder_name' => 'Assigned holder',
            ]
        );

        $this->assertSame(
            'in_use',
            $unit->fresh()->status
        );

        try {
            app(AssetConflictGuard::class)
                ->assertLoanInventoryAllowed($f[0]->id);

            $this->fail(
                'Assigned asset must not be available for vehicle loan.'
            );
        } catch (StockConflictException $e) {
            $this->assertStringContainsString(
                'peminjaman',
                $e->getMessage()
            );
        }

        $this->assertSame(
            'in_use',
            $unit->fresh()->status
        );

        $this->assertSame(
            0,
            app(InventoryLedger::class)->balance(
                $unit->item,
                $f[1]->id
            )
        );
    }

    public function test_enabled_transfer_rejects_open_work_order(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);

        [$f, $unit] = $this->linkedFixture();

        $destination = Company::query()->create([
            'name' => 'PT Transfer '.Str::random(8),
        ]);

        $this->draftWorkOrder($f);

        $before = $unit->events()->count();

        try {
            app(AssetWorkflow::class)->transferUnits(
                $unit->item,
                (int) $f[1]->id,
                (int) $destination->id,
                [$unit->id],
                (int) $f[3]->id,
                999001,
                false
            );

            $this->fail('Expected open work order conflict.');
        } catch (StockConflictException $e) {
            $this->assertStringContainsString(
                'Work Order',
                $e->getMessage()
            );
        }

        $this->assertSame('available', $unit->fresh()->status);

        $this->assertSame(
            (int) $f[1]->id,
            (int) $unit->fresh()->company_id
        );

        $this->assertSame(
            $before,
            $unit->events()->count()
        );

        $this->assertSame(
            1000,
            app(InventoryLedger::class)->balance(
                $unit->item,
                $f[1]->id
            )
        );
    }

    public function test_enabled_transfer_rejects_approved_vehicle_loan(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);

        [$f, $unit] = $this->linkedFixture();

        $destination = Company::query()->create([
            'name' => 'PT Transfer '.Str::random(8),
        ]);

        $loan = $this->loan($f);

        $this->event($loan, $f[3]);

        DB::table('maintenance_vehicle_loans')
            ->where('id', $loan->id)
            ->update(['status' => 'approved']);

        $before = $unit->events()->count();

        try {
            app(AssetWorkflow::class)->transferUnits(
                $unit->item,
                (int) $f[1]->id,
                (int) $destination->id,
                [$unit->id],
                (int) $f[3]->id,
                999002,
                false
            );

            $this->fail('Expected approved vehicle loan conflict.');
        } catch (StockConflictException $e) {
            $this->assertStringContainsString(
                'peminjaman',
                $e->getMessage()
            );
        }

        $this->assertSame('available', $unit->fresh()->status);

        $this->assertSame(
            (int) $f[1]->id,
            (int) $unit->fresh()->company_id
        );

        $this->assertSame(
            $before,
            $unit->events()->count()
        );

        $this->assertSame('approved', $loan->fresh()->status);
    }

    public function test_requested_vehicle_loan_does_not_reserve_asset(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);

        [$f, $unit] = $this->linkedFixture();

        $destination = Company::query()->create([
            'name' => 'PT Transfer '.Str::random(8),
        ]);

        $loan = $this->loan($f);

        app(AssetWorkflow::class)->transferUnits(
            $unit->item,
            (int) $f[1]->id,
            (int) $destination->id,
            [$unit->id],
            (int) $f[3]->id,
            999003,
            false
        );

        $this->assertSame(
            'in_transit',
            $unit->fresh()->status
        );

        $this->assertSame(
            'requested',
            $loan->fresh()->status
        );

        $this->assertSame(
            (int) $f[1]->id,
            (int) $f[0]->fresh()->company_id
        );

        try {
            app(AssetConflictGuard::class)
                ->assertLoanInventoryAllowed($f[0]->id);

            $this->fail('Asset in transit must not allow loan approval.');
        } catch (StockConflictException $e) {
            $this->assertStringContainsString(
                'peminjaman',
                $e->getMessage()
            );
        }
    }

    public function test_loan_approval_action_rejects_assigned_asset(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);

        [$f, $unit] = $this->linkedFixture();

        [$asset, $company, $borrower, $actor] = $f;

        $role = Role::findOrCreate(
            'test_asset_guard_officer',
            'web'
        );

        $actor->assignRole($role);

        foreach (
            [
                'assets.manage',
                'maintenance.vehicle-loans.view',
                'maintenance.vehicle-loans.approve',
            ] as $permission
        ) {
            $actor->givePermissionTo(
                Permission::findOrCreate(
                    $permission,
                    'web'
                )
            );
        }

        MaintenanceUserCompanyScope::query()
            ->forceCreate([
                'user_id' => $actor->id,
                'company_id' => $company->id,
                'sequence_no' => 1,
                'is_granted' => true,
                'actor_id' => $borrower->id,
                'reason' => 'Synthetic integration test scope',
                'created_at' => now()->subMinute(),
                'idempotency_key' => (string) Str::uuid(),
                'fingerprint' => hash('sha256', (string) Str::uuid()),
            ]);

        $loan = $this->loan($f);

        app(AssetWorkflow::class)->transition(
            $unit,
            $actor,
            'assign',
            [
                'operation_key' => (string) Str::uuid(),
                'holder_name' => 'Assigned holder',
            ]
        );

        $before = $unit->events()->count();

        try {
            app(
                DecideMaintenanceVehicleLoan::class
            )->execute(
                (int) $loan->id,
                'approve',
                0,
                'Synthetic approval',
                (string) Str::uuid(),
                $actor->fresh()
            );

            $this->fail('Expected loan approval conflict.');
        } catch (
            HttpException $e
        ) {
            $this->assertSame(409, $e->getStatusCode());

            $this->assertStringContainsString(
                'peminjaman',
                $e->getMessage()
            );
        }

        $this->assertSame('requested', $loan->fresh()->status);

        $this->assertSame(0, $loan->events()->count());

        $this->assertSame('in_use', $unit->fresh()->status);

        $this->assertSame(
            'Assigned holder',
            $unit->fresh()->holder_name
        );

        $this->assertSame(
            $before,
            $unit->events()->count()
        );

        $this->assertSame(
            0,
            app(InventoryLedger::class)->balance(
                $unit->item,
                $company->id
            )
        );
    }
}
