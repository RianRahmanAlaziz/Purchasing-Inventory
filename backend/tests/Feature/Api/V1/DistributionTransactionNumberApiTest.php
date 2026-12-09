<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Distribution\Actions\UpdateDistributionTransactionNumber;
use App\Domain\Distribution\Models\Distribution;
use App\Domain\Distribution\Models\DistributionEvent;
use App\Domain\Employee\Models\Department;
use App\Domain\Employee\Models\Employee;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Item\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class DistributionTransactionNumberApiTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    private Item $item;

    private User $actor;

    private int $roleSerial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        foreach (['distribution.view', 'distribution.create'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->company = Company::query()->create(['name' => 'PT QA Nomor Transaksi']);
        $category = Category::query()->create(['code' => 'QA-TXN', 'name' => 'QA Nomor Transaksi', 'is_active' => true]);
        $this->item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'QA-TXN-ITEM', 'name' => 'Kertas QA',
            'unit' => 'rim', 'item_type' => 'consumable', 'is_active' => true,
        ]);
        $this->actor = $this->actor(['distribution.view', 'distribution.create']);
        app(StockService::class)->adjustTo(
            (int) $this->item->id, '0.000', '20.000', 'Saldo awal pengujian nomor transaksi',
            (int) $this->actor->id, (string) Str::uuid(), (int) $this->company->id
        );
        Sanctum::actingAs($this->actor, ['*']);
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $role = Role::findOrCreate('transaction_number_test_'.(++$this->roleSerial), 'web');
        $role->syncPermissions($permissions);

        return User::factory()->create(['name' => 'Petugas QA', 'is_active' => true])->assignRole($role);
    }

    private function payload(): array
    {
        return [
            'recipient_name' => 'Budi QA', 'company_id' => $this->company->id,
            'purpose' => 'Perlengkapan kantor QA',
            'items' => [['item_id' => $this->item->id, 'quantity' => '1.000']],
        ];
    }

    private function create(?string $number = null): int
    {
        return (int) $this->postJson('/api/v1/distributions', $this->payload() + ['transaction_number' => $number])
            ->assertCreated()->json('data.id');
    }

    private function url(int $id): string
    {
        return '/api/v1/distributions/'.$id.'/transaction-number';
    }

    public function test_manual_number_is_trimmed_and_print_resource_preserves_automatic_number(): void
    {
        $id = $this->create('  SJ/GA/XII/2026/001  ');
        $this->getJson('/api/v1/distributions/'.$id)->assertOk()
            ->assertJsonPath('data.transaction_number', 'SJ/GA/XII/2026/001')
            ->assertJsonPath('data.distribution_number', sprintf('DIST-%06d', $id))
            ->assertJsonPath('data.status', 'completed');
        $this->assertSame('19.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame(1, DB::table('stock_movements')->where('movement_type', 'distribution_out')->count());
    }

    public function test_omitted_and_blank_numbers_remain_compatible_and_invalid_values_do_not_issue_stock(): void
    {
        $this->postJson('/api/v1/distributions', $this->payload())->assertCreated()->assertJsonPath('data.transaction_number', null);
        $id = $this->create('   ');
        $this->assertNull(Distribution::query()->findOrFail($id)->transaction_number);
        foreach ([str_repeat('x', 101), ['not-a-string'], 123] as $value) {
            $this->postJson('/api/v1/distributions', $this->payload() + ['transaction_number' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('transaction_number');
        }
        $this->assertSame('18.000', (string) $this->item->fresh()->stock_quantity);
        $id = $this->create('0');
        $this->getJson('/api/v1/distributions/'.$id)->assertOk()->assertJsonPath('data.transaction_number', '0');
    }

    public function test_duplicate_numbers_are_allowed_and_exact_lookup_is_scoped_to_the_selected_pt(): void
    {
        $first = $this->create('SJ/QA/001');
        $second = $this->create('sj/qa/001');
        $otherCompany = Company::query()->create(['name' => 'PT QA Lain']);
        $other = Distribution::query()->create([
            'distribution_number' => 'DIST-QA-OTHER', 'transaction_number' => 'SJ/QA/001',
            'company_id' => $otherCompany->id, 'recipient_name_snapshot' => 'Penerima PT lain',
            'requested_by' => $this->actor->id, 'purpose' => 'Dokumen PT lain',
            'status' => 'completed', 'requested_at' => now(),
        ]);
        $url = '/api/v1/distributions?'.http_build_query([
            'company_id' => $this->company->id, 'transaction_number' => '  SJ/QA/001  ', 'per_page' => 100,
        ]);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->assertSame([$second, $first], array_column($response->json('data'), 'id'));
        $this->getJson('/api/v1/distributions?'.http_build_query([
            'company_id' => $otherCompany->id, 'transaction_number' => 'SJ/QA/001',
        ]))->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $other->id);
        $this->getJson('/api/v1/distributions?transaction_number=SJ%2FQA%2F00')->assertOk()->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_search_matches_manual_automatic_and_recipient_numbers_without_bypassing_company_scope(): void
    {
        $id = $this->create('SJ-QA-UNIQUE');
        foreach (['SJ-QA-UNIQUE', sprintf('DIST-%06d', $id), 'Budi QA'] as $search) {
            $this->getJson('/api/v1/distributions?'.http_build_query(['q' => $search]))
                ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $id);
        }
        $otherCompany = Company::query()->create(['name' => 'PT QA Tanpa Hasil']);
        $this->getJson('/api/v1/distributions?'.http_build_query(['q' => 'SJ-QA-UNIQUE', 'company_id' => $otherCompany->id]))
            ->assertOk()->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_manual_number_participates_in_idempotency_and_legacy_omission_keeps_the_original_fingerprint_shape(): void
    {
        $this->withHeader('Idempotency-Key', (string) Str::uuid());
        $id = $this->postJson('/api/v1/distributions', $this->payload())->assertCreated()->json('data.id');
        $this->assertSame(hash('sha256', json_encode([$this->actor->id, $this->payload()], JSON_THROW_ON_ERROR)), Distribution::query()->findOrFail($id)->creation_fingerprint);
        $this->postJson('/api/v1/distributions', $this->payload())->assertCreated()->assertJsonPath('data.id', $id);

        $this->withHeader('Idempotency-Key', (string) Str::uuid());
        $numbered = $this->create('SJ/RETRY/001');
        $this->postJson('/api/v1/distributions', $this->payload() + ['transaction_number' => ' SJ/RETRY/001 '])
            ->assertCreated()->assertJsonPath('data.id', $numbered);
        $this->postJson('/api/v1/distributions', $this->payload() + ['transaction_number' => 'SJ/RETRY/002'])->assertConflict();
        $this->assertSame('18.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame(2, DB::table('stock_movements')->where('movement_type', 'distribution_out')->count());
    }

    public function test_metadata_update_clear_and_retry_are_audited_without_touching_stock_status_or_lines(): void
    {
        $id = $this->create();
        $before = Distribution::query()->findOrFail($id)->getAttributes();
        unset($before['transaction_number'], $before['updated_at']);
        $lines = DB::table('distribution_items')->where('distribution_id', $id)->get()->toJson();
        $movements = DB::table('stock_movements')->get()->toJson();
        $this->patchJson($this->url($id), ['transaction_number' => ' SJ/UPDATED/001 '])->assertOk()
            ->assertJsonPath('data.transaction_number', 'SJ/UPDATED/001');
        $this->patchJson($this->url($id), ['transaction_number' => 'SJ/UPDATED/001'])->assertOk();
        $events = DistributionEvent::query()->where('distribution_id', $id)->where('action', 'transaction_number_updated');
        $this->assertSame(1, $events->count());
        $event = $events->sole();
        $this->assertSame($this->actor->id, $event->actor_id);
        $this->assertSame('completed', $event->from_status);
        $this->assertSame('completed', $event->to_status);
        $this->assertStringContainsString($this->actor->name, $event->notes);
        $this->assertStringContainsString('SJ/UPDATED/001', $event->notes);
        $this->patchJson($this->url($id), ['transaction_number' => '   '])->assertOk()->assertJsonPath('data.transaction_number', null);
        $this->assertSame(2, $events->count());
        $this->assertStringContainsString('SJ/UPDATED/001', $events->orderByDesc('id')->first()->notes);
        $after = Distribution::query()->findOrFail($id)->getAttributes();
        unset($after['transaction_number'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertSame($lines, DB::table('distribution_items')->where('distribution_id', $id)->get()->toJson());
        $this->assertSame($movements, DB::table('stock_movements')->get()->toJson());
        $this->assertSame('19.000', (string) $this->item->fresh()->stock_quantity);
    }

    public function test_metadata_endpoint_rejects_unrelated_fields_invalid_input_and_users_without_create_permission(): void
    {
        $id = $this->create('SJ/ORIGINAL');
        $this->patchJson($this->url($id), [])->assertUnprocessable()->assertJsonValidationErrors('transaction_number');
        $this->patchJson($this->url($id), ['transaction_number' => str_repeat('x', 101)])
            ->assertUnprocessable()->assertJsonValidationErrors('transaction_number');
        foreach (['company_id' => 2, 'status' => 'sent', 'distribution_number' => 'OVERRIDE', 'items' => [['quantity' => 100]]] as $field => $value) {
            $this->patchJson($this->url($id), ['transaction_number' => 'SJ/WRONG', $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        Sanctum::actingAs($this->actor(['distribution.view']), ['*']);
        $this->patchJson($this->url($id), ['transaction_number' => 'SJ/WRONG'])->assertForbidden();
        Sanctum::actingAs($this->actor(['distribution.create']), ['*']);
        $this->patchJson($this->url($id), ['transaction_number' => 'SJ/WRONG'])->assertForbidden();
        $this->assertSame('SJ/ORIGINAL', Distribution::query()->findOrFail($id)->transaction_number);
    }

    public function test_exact_lookup_and_metadata_edit_do_not_expose_other_employee_documents(): void
    {
        $id = $this->create('SJ/PRIVATE');
        $employeeUser = $this->actor(['distribution.create']);
        $department = Department::query()->create(['code' => 'QA-TXN-DEPT', 'name' => 'QA Department', 'is_active' => true]);
        $employee = Employee::query()->create([
            'department_id' => $department->id, 'user_id' => $employeeUser->id,
            'employee_number' => 'QA-TXN-EMP', 'name' => 'Pemegang Sendiri', 'is_active' => true,
        ]);
        $own = Distribution::query()->create([
            'distribution_number' => 'DIST-QA-OWN', 'transaction_number' => 'SJ/OWN',
            'company_id' => $this->company->id, 'employee_id' => $employee->id,
            'requested_by' => $employeeUser->id, 'purpose' => 'Dokumen sendiri',
            'status' => 'completed', 'requested_at' => now(),
        ]);
        Sanctum::actingAs($employeeUser, ['employee:self']);
        $this->getJson('/api/v1/distributions?'.http_build_query([
            'company_id' => $this->company->id, 'transaction_number' => 'SJ/PRIVATE',
        ]))->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->patchJson($this->url($id), ['transaction_number' => 'SJ/WRONG'])->assertForbidden();
        $this->patchJson($this->url($own->id), ['transaction_number' => 'SJ/OWN/UPDATED'])->assertOk();
    }

    public function test_metadata_change_rolls_back_if_its_audit_event_cannot_be_saved(): void
    {
        $id = $this->create('SJ/BEFORE');
        DistributionEvent::creating(static function (DistributionEvent $event): void {
            if ($event->action === 'transaction_number_updated') {
                throw new RuntimeException('Simulasi kegagalan audit');
            }
        });
        try {
            app(UpdateDistributionTransactionNumber::class)->execute(Distribution::query()->findOrFail($id), 'SJ/AFTER', $this->actor);
            $this->fail('Perubahan nomor tanpa audit harus dibatalkan.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulasi kegagalan audit', $exception->getMessage());
        } finally {
            DistributionEvent::flushEventListeners();
        }
        $this->assertSame('SJ/BEFORE', Distribution::query()->findOrFail($id)->transaction_number);
        $this->assertSame('19.000', (string) $this->item->fresh()->stock_quantity);
    }
}
