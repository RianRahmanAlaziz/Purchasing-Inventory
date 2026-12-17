<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Inventory\Exceptions\StockConflictException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use Illuminate\Support\Str;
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
        $this->event($loan, $f[3], ['sequence_no' => 2, 'event_type' => 'cancel',
            'from_status' => 'approved', 'to_status' => 'cancelled']);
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
        $row = new MaintenanceWorkOrder();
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
            'category_id' => $category->id, 'sku' => 'G-'.Str::random(12), 'name' => 'Guard asset',
            'unit' => 'pcs', 'item_type' => 'office_asset', 'minimum_stock' => '0.000', 'is_active' => true,
        ]);
        app(InventoryLedger::class)->change($item, $f[1]->id, 1000, $f[3]->id, 'adjustment',
            ['operation_key' => 'test:'.Str::uuid()], 'Synthetic balance');
        app(AssetWorkflow::class)->registerUnits($item, $f[1]->id, 1, $f[3]->id,
            ['source_type' => 'test_stock', 'source_id' => $item->id]);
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
        $actor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('assets.manage', 'web'));
        $loan = $this->loan($f);
        $this->event($loan, $actor);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $key = (string) Str::uuid();
        $before = $unit->events()->count();

        try {
            app(AssetWorkflow::class)->transition($unit, $actor, 'assign', [
                'operation_key' => $key, 'holder_name' => 'Test holder',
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
        $actor->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('assets.manage', 'web'));
        $workflow = app(AssetWorkflow::class);
        $assignment = ['operation_key' => (string) Str::uuid(), 'holder_name' => 'Original holder'];
        $workflow->transition($unit, $actor, 'assign', $assignment);
        $this->draftWorkOrder($f);
        $before = $unit->events()->count();
        $workflow->transition($unit->fresh(), $actor, 'assign', $assignment);

        try {
            $workflow->transition($unit->fresh(), $actor, 'reassign', [
                'operation_key' => (string) Str::uuid(), 'holder_name' => 'New holder',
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
}
