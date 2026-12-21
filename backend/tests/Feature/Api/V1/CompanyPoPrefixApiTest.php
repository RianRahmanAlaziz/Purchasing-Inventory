<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Department;
use App\Domain\Employee\Models\Employee;
use App\Domain\Item\Models\Item;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class CompanyPoPrefixApiTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    private Supplier $supplier;

    private Employee $employee;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $permissions = ['companies.view', 'companies.manage', 'po.view', 'po.create', 'po.update'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate('super_admin', 'web');
        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs(User::factory()->create(['is_active' => true])->assignRole($role), ['*']);
        $this->company = Company::query()->create(['name' => 'PT Numbering First', 'po_prefix' => 'SMT']);
        $department = Department::query()->create(['code' => 'PREFIX-DEPT', 'name' => 'Pemohon Prefix', 'is_active' => true]);
        $this->employee = Employee::query()->create(['employee_number' => 'PREFIX-EMP', 'name' => 'Pemohon Prefix', 'department_id' => $department->id, 'is_active' => true]);
        $this->supplier = Supplier::query()->create(['code' => 'PREFIX-SUP', 'name' => 'Supplier Prefix', 'normalized_name' => 'supplier prefix', 'is_active' => true]);
        $category = Category::query()->create(['code' => 'PREFIX-CAT', 'name' => 'Kategori Prefix', 'is_active' => true]);
        $this->item = Item::query()->create(['category_id' => $category->id, 'sku' => 'PREFIX-SKU', 'name' => 'Barang Prefix', 'unit' => 'pcs', 'minimum_stock' => '0.000', 'is_active' => true]);
    }

    private function payload(?Company $company = null): array
    {
        return ['company_id' => ($company ?? $this->company)->id, 'supplier_id' => $this->supplier->id,
            'requested_for_employee_id' => $this->employee->id, 'requested_for_department_id' => $this->employee->department_id,
            'order_date' => '2026-12-07', 'items' => [['item_id' => $this->item->id, 'quantity' => '1.000', 'unit_price' => '10000.00']], 'tax_rate_ids' => []];
    }

    private function createPo(?Company $company = null): PurchaseOrder
    {
        $id = $this->postJson('/api/v1/purchase-orders', $this->payload($company))->assertCreated()->json('data.id');

        return PurchaseOrder::query()->findOrFail($id);
    }

    public function test_company_prefix_is_optional_normalized_and_available_in_existing_suggestions(): void
    {
        $id = $this->postJson('/api/v1/companies', ['name' => 'PT Numbering Second', 'po_prefix' => ' rjp '])
            ->assertCreated()->assertJsonPath('data.po_prefix', 'RJP')->json('data.id');
        $this->getJson('/api/v1/companies/'.$id)->assertOk()->assertJsonPath('data.po_prefix', 'RJP');
        $this->patchJson('/api/v1/companies/'.$id, ['phone' => '021-123'])->assertOk()->assertJsonPath('data.po_prefix', 'RJP');
        $role = Role::findOrCreate('prefix_suggestion_reader', 'web');
        $role->syncPermissions(['po.view', 'companies.view']);
        Sanctum::actingAs(User::factory()->create(['is_active' => true])->assignRole($role), ['*']);
        $this->getJson('/api/v1/companies')->assertForbidden();
        $this->getJson('/api/v1/purchase-orders/suggestions/companies')->assertOk()
            ->assertJsonFragment(['id' => $id, 'po_prefix' => 'RJP']);
    }

    public function test_company_prefix_can_be_omitted_or_cleared_without_requiring_old_clients_to_send_it(): void
    {
        $this->postJson('/api/v1/companies', ['name' => 'PT Numbering Without Code'])->assertCreated()->assertJsonPath('data.po_prefix', null);
        $this->patchJson('/api/v1/companies/'.$this->company->id, ['po_prefix' => '   '])->assertOk()->assertJsonPath('data.po_prefix', null);
        $po = $this->createPo();
        $this->assertSame('PO-000001', $po->po_number);
        $this->assertSame('PO', $po->po_number_prefix);
    }

    public function test_invalid_duplicate_and_deleted_company_prefixes_are_rejected_without_changing_the_original(): void
    {
        foreach (['A', '1AB', 'SM-T', 'SM T', 'ABCDEFGHI', '<script>', 123] as $prefix) {
            $this->postJson('/api/v1/companies', ['name' => 'PT Invalid Prefix', 'po_prefix' => $prefix])->assertUnprocessable()->assertJsonValidationErrors('po_prefix');
        }
        $this->postJson('/api/v1/companies', ['name' => 'PT Duplicate Prefix', 'po_prefix' => 'smt'])->assertUnprocessable()->assertJsonValidationErrors('po_prefix');
        $this->patchJson('/api/v1/companies/'.$this->company->id, ['po_prefix' => 'smt'])->assertOk()->assertJsonPath('data.po_prefix', 'SMT');
        $deleted = Company::query()->create(['name' => 'PT Deleted Prefix', 'po_prefix' => 'OLD']);
        $deleted->delete();
        $this->postJson('/api/v1/companies', ['name' => 'PT Reused Prefix', 'po_prefix' => 'old'])->assertUnprocessable()->assertJsonValidationErrors('po_prefix');
        $this->assertSame('SMT', $this->company->fresh()->po_prefix);
    }

    public function test_new_po_numbers_use_independent_issuer_sequences_and_shared_master_item(): void
    {
        $beforeStock = (string) $this->item->fresh()->stock_quantity;
        $beforeMovements = DB::table('stock_movements')->count();
        foreach ([$this->company, Company::query()->create(['name' => 'PT Radian Numbering', 'po_prefix' => 'RJP']), Company::query()->create(['name' => 'PT Utama Numbering', 'po_prefix' => 'URS'])] as $company) {
            $po = $this->createPo($company);
            $this->assertSame($company->po_prefix.'-000001', $po->po_number);
            $this->assertSame($company->po_prefix, $po->po_number_prefix);
            $this->getJson('/api/v1/purchase-orders/'.$po->id)->assertOk()->assertJsonPath('data.po_number', $po->po_number);
        }
        $this->assertSame('SMT-000002', $this->createPo($this->company)->po_number);
        $this->assertSame($beforeStock, (string) $this->item->fresh()->stock_quantity);
        $this->assertSame($beforeMovements, DB::table('stock_movements')->count());
    }

    public function test_deleted_and_reassigned_drafts_do_not_release_their_sequence_numbers(): void
    {
        $first = $this->createPo();
        $first->delete();
        $second = $this->createPo();
        $this->assertSame('SMT-000002', $second->po_number);
        $destination = Company::query()->create(['name' => 'PT Sequence Destination', 'po_prefix' => 'RJP']);
        $this->patchJson('/api/v1/purchase-orders/'.$second->id, ['company_id' => $destination->id])
            ->assertOk()->assertJsonPath('data.po_number', 'RJP-000001');
        $this->assertSame('SMT-000003', $this->createPo()->po_number);
        $this->assertSame('SMT-000001', PurchaseOrder::withTrashed()->findOrFail($first->id)->po_number);
    }

    public function test_number_allocation_rolls_back_with_the_caller_transaction(): void
    {
        DB::beginTransaction();
        try {
            $this->assertSame('SMT-000001', $this->createPo()->po_number);
        } finally {
            DB::rollBack();
        }

        $this->assertSame('SMT-000001', $this->createPo()->po_number);
    }

    public function test_company_rename_or_prefix_change_does_not_renumber_existing_po_or_its_snapshot(): void
    {
        $po = $this->createPo();
        $number = $po->po_number;
        $snapshot = $po->company_snapshot;
        $this->patchJson('/api/v1/companies/'.$this->company->id, ['name' => 'PT Renamed Numbering', 'po_prefix' => 'NEW'])->assertOk();
        $this->patchJson('/api/v1/purchase-orders/'.$po->id, ['notes' => 'Catatan baru'])->assertOk()->assertJsonPath('data.po_number', $number);
        $this->assertSame('SMT', $po->fresh()->po_number_prefix);
        $this->assertSame($snapshot, $po->fresh()->company_snapshot);
        $next = $this->createPo();
        $this->assertSame('NEW-000002', $next->po_number);
    }

    public function test_legacy_numbers_never_change_even_when_its_draft_switches_issuer_company(): void
    {
        $po = $this->createPo();
        DB::table('purchase_orders')->where('id', $po->id)->update(['po_number' => 'PO-LEGACY-2026-001', 'po_number_prefix' => null]);
        $other = Company::query()->create(['name' => 'PT Legacy Destination', 'po_prefix' => 'RJP']);
        $this->patchJson('/api/v1/purchase-orders/'.$po->id, ['company_id' => $other->id, 'notes' => 'Tetap nomor dokumen lama'])
            ->assertOk()->assertJsonPath('data.po_number', 'PO-LEGACY-2026-001')->assertJsonPath('data.company_id', $other->id);
        $this->assertNull($po->fresh()->po_number_prefix);
    }

    public function test_new_draft_switching_issuer_uses_the_destination_prefix_without_changing_its_id_or_stock(): void
    {
        $po = $this->createPo();
        $other = Company::query()->create(['name' => 'PT Draft Destination', 'po_prefix' => 'RJP']);
        $fallback = Company::query()->create(['name' => 'PT Draft Without Code']);
        $beforeMovements = DB::table('stock_movements')->count();
        $beforeStock = (string) $this->item->fresh()->stock_quantity;
        $this->patchJson('/api/v1/purchase-orders/'.$po->id, ['company_id' => $other->id])->assertOk()->assertJsonPath('data.id', $po->id)->assertJsonPath('data.po_number', 'RJP-000001');
        $this->assertSame('RJP', $po->fresh()->po_number_prefix);
        $this->assertSame($other->name, $po->fresh()->company_snapshot['name']);
        $this->patchJson('/api/v1/purchase-orders/'.$po->id, ['company_id' => $fallback->id])->assertOk()->assertJsonPath('data.po_number', 'PO-000001');
        $this->assertSame('PO', $po->fresh()->po_number_prefix);
        $this->assertSame($beforeStock, (string) $this->item->fresh()->stock_quantity);
        $this->assertSame($beforeMovements, DB::table('stock_movements')->count());
    }

    public function test_existing_colliding_legacy_code_is_preserved_and_new_number_advances(): void
    {
        $po = $this->createPo();
        $legacy = $this->createPo();
        $destination = Company::query()->create(['name' => 'PT Collision Destination', 'po_prefix' => 'URS']);
        $collision = 'URS-000001';
        DB::table('purchase_orders')->where('id', $legacy->id)->update(['po_number' => $collision, 'po_number_prefix' => null]);
        $this->patchJson('/api/v1/purchase-orders/'.$po->id, ['company_id' => $destination->id])->assertOk()->assertJsonPath('data.po_number', 'URS-000002');
        $this->assertSame($collision, $legacy->fresh()->po_number);
        $this->assertSame('URS', $po->fresh()->po_number_prefix);
    }

    public function test_numbering_metadata_cannot_be_chosen_by_the_po_client_and_company_management_stays_protected(): void
    {
        $this->postJson('/api/v1/purchase-orders', $this->payload() + ['po_number' => 'FORGED', 'po_number_prefix' => 'FAKE'])
            ->assertCreated()->assertJsonMissing(['po_number' => 'FORGED']);
        $role = Role::findOrCreate('prefix_non_manager', 'web');
        $role->syncPermissions(['po.view', 'companies.view']);
        Sanctum::actingAs(User::factory()->create(['is_active' => true])->assignRole($role), ['*']);
        $this->patchJson('/api/v1/companies/'.$this->company->id, ['po_prefix' => 'FAKE'])->assertForbidden();
        $this->assertSame('SMT', $this->company->fresh()->po_prefix);
    }
}
