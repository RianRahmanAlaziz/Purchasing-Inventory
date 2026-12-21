<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceAssetDisposalApiTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    private const URL = '/api/v1/maintenance/asset-disposals';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        config(['asset_integration.conflict_guard_enabled' => true]);
        app(AssetTransactionCoordinator::class)->acquire();
        app(ModulePermissionRegistrar::class)->register(['inventory.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::create(['name' => 'disposal-'.Str::uuid(), 'guard_name' => 'web']));
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function setupAsset(bool $linked = true): array
    {
        $f = $this->fixture();
        $admin = $this->actor(['maintenance.company-scopes.manage']);
        $staff = $this->actor(['maintenance.asset-disposals.view', 'maintenance.asset-disposals.create',
            'maintenance.asset-disposals.approve', 'maintenance.asset-disposals.cancel',
            'inventory.transfer.create', 'inventory.transfer.send', 'assets.manage']);
        $approver = $this->actor(['maintenance.asset-disposals.view', 'maintenance.asset-disposals.approve',
            'maintenance.asset-disposals.reject', 'maintenance.asset-disposals.complete', 'maintenance.asset-disposals.cancel', 'inventory.view']);
        foreach ([$staff, $approver] as $actor) {
            app(ChangeMaintenanceCompanyScope::class)->execute($actor->id, $f[1]->id, true,
                'Verified fixture scope', (string) Str::uuid(), $admin);
        }
        $unit = null;
        if ($linked) {
            $category = Category::query()->create(['code' => 'DP-'.Str::random(8), 'name' => 'Disposal fixture', 'is_active' => true]);
            $item = Item::query()->create([
                'category_id' => $category->id, 'sku' => 'DP-'.Str::random(12), 'name' => 'Disposal asset',
                'unit' => 'pcs', 'item_type' => 'office_asset', 'minimum_stock' => '0.000', 'is_active' => true,
            ]);
            app(InventoryLedger::class)->change($item, $f[1]->id, 1000, $staff->id, 'adjustment',
                ['operation_key' => 'test:'.Str::uuid()], 'Synthetic disposal balance');
            app(AssetWorkflow::class)->registerUnits($item, $f[1]->id, 1, $staff->id, [
                'source_type' => 'test_stock', 'source_id' => $item->id,
            ]);
            $unit = OfficeAsset::query()->where('item_id', $item->id)->sole();
            $f[0]->forceFill(['office_asset_id' => $unit->id, 'item_id' => $item->id, 'asset_code' => $unit->asset_code])->save();
        }

        return [$f, $unit, $staff, $approver, $admin];
    }

    private function payload(array $f): array
    {
        return ['asset_id' => (int) $f[0]->id, 'disposal_type' => 'scrap', 'reason' => 'Beyond economic repair',
            'idempotency_key' => (string) Str::uuid()];
    }

    private function step(int $sequence = 0): array
    {
        return ['expected_sequence_no' => $sequence, 'reason' => 'Verified physical disposal',
            'idempotency_key' => (string) Str::uuid()];
    }

    private function requested(array $f, User $staff): int
    {
        Sanctum::actingAs($staff);

        return (int) $this->postJson(self::URL, $this->payload($f))->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');
    }

    public function test_available_asset_complete_decrements_once_and_preserves_identity(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        Sanctum::actingAs($staff);
        $payload = $this->payload($f);
        $id = $this->postJson(self::URL, $payload)->assertCreated()->json('data.id');
        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertForbidden();
        Sanctum::actingAs($approver);
        $approve = $this->step();
        $this->postJson(self::URL.'/'.$id.'/approve', $approve)->assertCreated()->assertJsonPath('data.to_status', 'approved');
        $this->postJson(self::URL.'/'.$id.'/approve', $approve)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->postJson(self::URL.'/'.$id.'/complete', $this->step(1))->assertUnprocessable();
        $complete = $this->step(1) + ['release_reference' => 'BAST-DSP-001'];
        $this->postJson(self::URL.'/'.$id.'/complete', $complete)->assertCreated()->assertJsonPath('data.to_status', 'completed');
        $this->postJson(self::URL.'/'.$id.'/complete', $complete)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->assertDatabaseHas('stock_movements', ['asset_id' => $unit->id, 'movement_type' => 'asset_disposal', 'quantity_change' => '-1.000']);
        $this->assertSame(1, DB::table('stock_movements')->where('asset_id', $unit->id)->where('movement_type', 'asset_disposal')->count());
        $this->assertSame('disposed', $unit->fresh()->status);
        $this->assertFalse($f[0]->fresh()->is_active);
        $this->assertSame($unit->asset_code, $f[0]->fresh()->asset_code);
        $this->assertSame((int) $f[1]->id, (int) $f[0]->fresh()->company_id);
        $this->assertDatabaseHas('asset_events', ['office_asset_id' => $unit->id, 'action' => 'disposed', 'to_status' => 'disposed']);
        $this->getJson(self::URL.'/'.$id)->assertOk()->assertJsonPath('data.sequence_no', 2)->assertJsonPath('data.events.1.release_reference', 'BAST-DSP-001');
        $this->getJson(self::URL.'?company_id='.$f[1]->id.'&status=completed')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/inventory/overview?company_id='.$f[1]->id.'&item_type=office_asset&summary_only=1')
            ->assertOk()->assertJsonPath('data.totals.assets_disposed', 1)
            ->assertJsonPath('data.totals.controlled_quantity', '0.000');
    }

    public function test_damaged_asset_releases_without_another_stock_decrement(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        app(AssetWorkflow::class)->transition($unit, $staff, 'condition', [
            'condition' => 'damaged', 'operation_key' => (string) Str::uuid(), 'reason' => 'Physical damage',
        ]);
        $id = $this->requested($f, $staff);
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertCreated();
        $this->postJson(self::URL.'/'.$id.'/complete', $this->step(1) + ['release_reference' => 'BAST-DMG-001'])->assertCreated();
        $this->assertSame(0, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->assertDatabaseMissing('stock_movements', ['asset_id' => $unit->id, 'movement_type' => 'asset_disposal']);
        $this->assertSame('disposed', $unit->fresh()->status);
        $this->assertSame('damaged', $unit->fresh()->condition);
    }

    public function test_legacy_asset_without_inventory_link_has_no_stock_movement(): void
    {
        [$f, , $staff, $approver] = $this->setupAsset(false);
        $id = $this->requested($f, $staff);
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertCreated();
        $this->postJson(self::URL.'/'.$id.'/complete', $this->step(1) + ['release_reference' => 'BAST-LEG-001'])->assertCreated();
        $this->assertFalse($f[0]->fresh()->is_active);
        $this->assertDatabaseMissing('stock_movements', ['operation_key' => 'asset-disposal:'.$id]);
    }

    public function test_approved_disposal_blocks_transfer_and_cancel_restores_outbound(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        $id = $this->requested($f, $staff);
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertCreated();
        $destination = Company::query()->create(['name' => 'PT Disposal Transfer '.Str::uuid()]);
        Sanctum::actingAs($staff);
        $transfer = $this->postJson('/api/v1/inventory-transfers', [
            'from_company_id' => $f[1]->id, 'to_company_id' => $destination->id,
            'items' => [['item_id' => $unit->item_id, 'quantity' => '1.000', 'asset_ids' => [$unit->id]]],
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/inventory-transfers/'.$transfer.'/send')->assertConflict();
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
        $this->postJson(self::URL.'/'.$id.'/cancel', $this->step(1))->assertCreated();
        $this->postJson('/api/v1/inventory-transfers/'.$transfer.'/send')->assertOk();
        $this->assertSame('in_transit', $unit->fresh()->status);
    }

    public function test_approved_loan_blocks_disposal_and_scope_is_required(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        $loan = $this->loan($f);
        $this->event($loan, $f[3]);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $id = $this->requested($f, $staff);
        $outsider = $this->actor(['maintenance.asset-disposals.view', 'maintenance.asset-disposals.approve']);
        Sanctum::actingAs($outsider);
        $this->getJson(self::URL.'/'.$id)->assertForbidden();
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertForbidden();
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertConflict();
        $this->assertDatabaseHas('maintenance_asset_disposals', ['id' => $id, 'status' => 'requested']);
        $this->assertDatabaseMissing('maintenance_asset_disposal_events', ['disposal_id' => $id]);
        $this->assertSame('available', $unit->fresh()->status);
        $this->assertSame(1000, app(InventoryLedger::class)->balance($unit->item, $f[1]->id));
    }

    public function test_permission_migration_never_grants_role_and_guard_gate_is_respected(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all();
        $migration = require database_path('migrations/2026_12_17_090002_register_maintenance_asset_disposal_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all());
        [$f, , $staff] = $this->setupAsset(false);
        Sanctum::actingAs($staff);
        config(['asset_integration.conflict_guard_enabled' => false]);
        $this->postJson(self::URL, $this->payload($f))->assertConflict();
    }

    public function test_second_approval_conflicts_and_in_use_asset_cannot_be_disposed(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        $first = $this->requested($f, $staff);
        $second = $this->requested($f, $staff);
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$first.'/approve', $this->step())->assertCreated();
        $this->postJson(self::URL.'/'.$second.'/approve', $this->step())->assertConflict();
        $this->postJson(self::URL.'/'.$first.'/cancel', $this->step(1))->assertCreated();
        app(AssetWorkflow::class)->transition($unit, $staff, 'assign', [
            'operation_key' => (string) Str::uuid(), 'holder_name' => 'Disposal race owner',
        ]);
        $this->postJson(self::URL.'/'.$second.'/approve', $this->step())->assertConflict();
        $this->assertDatabaseHas('maintenance_asset_disposals', ['id' => $second, 'status' => 'requested']);
        $this->assertDatabaseMissing('maintenance_asset_disposal_events', ['disposal_id' => $second]);
        $this->assertSame('in_use', $unit->fresh()->status);
    }

    public function test_release_reference_cannot_be_spoofed_or_overwrite_completed_event(): void
    {
        [$f, $unit, $staff, $approver] = $this->setupAsset();
        $id = $this->requested($f, $staff);
        Sanctum::actingAs($approver);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step() + ['actor_id' => $staff->id])->assertUnprocessable();
        $this->postJson(self::URL.'/'.$id.'/approve', $this->step())->assertCreated();
        $payload = $this->step(1) + ['release_reference' => 'BAST-VERIFIED-001'];
        $this->postJson(self::URL.'/'.$id.'/complete', $payload)->assertCreated();
        $this->postJson(self::URL.'/'.$id.'/complete', array_replace($payload, ['release_reference' => 'OTHER']))->assertConflict();
        $this->postJson(self::URL.'/'.$id.'/cancel', $this->step(1))->assertConflict();
        $this->assertDatabaseHas('maintenance_asset_disposal_events', [
            'disposal_id' => $id, 'event_type' => 'complete', 'release_reference' => 'BAST-VERIFIED-001',
        ]);
        $this->assertSame(1, DB::table('stock_movements')->where('asset_id', $unit->id)->where('movement_type', 'asset_disposal')->count());
    }
}
