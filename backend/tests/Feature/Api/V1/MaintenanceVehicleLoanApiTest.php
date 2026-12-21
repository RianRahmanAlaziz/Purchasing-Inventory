<?php
declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Employee\Models\Department;
use App\Domain\Employee\Models\Employee;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceVehicleLoanApiTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;
    private const URL = '/api/v1/maintenance/vehicle-loans';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function ready(): array
    {
        $f = $this->fixture();
        $user = $f[2];
        $department = Department::query()->create(['code' => 'VL-'.Str::random(8), 'name' => 'Loan test '.Str::uuid(), 'is_active' => true]);
        Employee::query()->create(['department_id' => $department->id, 'user_id' => $user->id,
            'employee_number' => 'VL-'.Str::random(12), 'name' => $user->name, 'email' => $user->email, 'is_active' => true]);
        $user->givePermissionTo(['maintenance.vehicle-loans.create', 'maintenance.vehicle-loans.view-own']);
        $admin = $f[3];
        $admin->assignRole(Role::create(['name' => 'loan-admin-'.Str::uuid(), 'guard_name' => 'web']));
        $admin->givePermissionTo('maintenance.company-scopes.manage');
        $this->scope($user, $f, true);
        Sanctum::actingAs($user);
        return $f;
    }

    private function scope(User $user, array $f, bool $grant): void
    {
        app(ChangeMaintenanceCompanyScope::class)->execute((int) $user->id, (int) $f[1]->id,
            $grant, 'Verified synthetic entitlement', (string) Str::uuid(), $f[3]);
    }

    private function payload(array $f): array
    {
        return ['asset_id' => (int) $f[0]->id, 'planned_start_at' => now('UTC')->addHour()->format('Y-m-d\TH:i:sP'),
            'planned_end_at' => now('UTC')->addHours(3)->format('Y-m-d\TH:i:sP'),
            'purpose' => 'Operational trip', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_request_and_exact_replay_do_not_reserve_vehicle(): void
    {
        $f = $this->ready();
        $p = $this->payload($f);
        $id = $this->postJson(self::URL, $p)->assertCreated()->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.borrower_id', $f[2]->id)->assertJsonPath('data.company_id', $f[1]->id)->json('data.id');
        $this->postJson(self::URL, $p)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('meta.replayed', true);
        $this->postJson(self::URL, array_replace($p, ['purpose' => 'Different trip']))->assertConflict();
        $this->postJson(self::URL, array_replace($p, ['idempotency_key' => (string) Str::uuid()]))->assertCreated();
        $loan = MaintenanceVehicleLoan::query()->findOrFail($id);
        $this->assertNull($loan->outstanding_asset_id);
        $this->assertSame(0, $loan->events()->count());
    }

    public function test_strict_input_and_invalid_period(): void
    {
        $f = $this->ready();
        $p = $this->payload($f);
        foreach (['borrower_id', 'company_id', 'status'] as $field) {
            $this->postJson(self::URL, $p + [$field => 1])->assertUnprocessable();
        }
        $this->postJson(self::URL, array_replace($p, ['planned_start_at' => '2027-01-01T10:00:00']))->assertUnprocessable();
        $this->postJson(self::URL, array_replace($p, ['planned_end_at' => $p['planned_start_at']]))->assertUnprocessable();
        $this->postJson(self::URL, array_replace($p, ['asset_id' => (string) $p['asset_id']]))->assertUnprocessable();
    }

    public function test_scope_and_vehicle_eligibility(): void
    {
        $f = $this->ready();
        $other = $this->fixture();
        $this->postJson(self::URL, $this->payload($other))->assertForbidden();
        $f[0]->forceFill(['is_active' => false])->save();
        $this->postJson(self::URL, $this->payload($f))->assertConflict();
        $this->scope($f[2], $f, false);
        $this->postJson(self::URL, $this->payload($f))->assertForbidden();
    }

    public function test_own_history_survives_scope_revocation_and_other_borrower_denied(): void
    {
        $f = $this->ready();
        $id = $this->postJson(self::URL, $this->payload($f))->assertCreated()->json('data.id');
        $other = $this->loan($this->fixture());
        $this->scope($f[2], $f, false);
        $this->getJson('/api/v1/maintenance/my-vehicle-loans')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson(self::URL.'/'.$id)->assertOk()->assertJsonMissingPath('data.idempotency_key');
        $this->getJson(self::URL.'/'.$other->id)->assertForbidden();
    }

    public function test_vehicle_catalog_and_officer_list_are_company_scoped(): void
    {
        $f = $this->ready();
        $other = $this->fixture();
        $this->getJson(self::URL.'/vehicles?company_id='.$f[1]->id)->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson(self::URL.'/vehicles?company_id='.$other[1]->id)->assertForbidden();
        $id = $this->postJson(self::URL, $this->payload($f))->assertCreated()->json('data.id');
        $officer = $other[3];
        $officer->assignRole(Role::create(['name' => 'loan-reader-'.Str::uuid(), 'guard_name' => 'web']));
        $officer->givePermissionTo('maintenance.vehicle-loans.view');
        $this->scope($officer, $f, true);
        Sanctum::actingAs($officer);
        $this->getJson(self::URL.'?company_id='.$f[1]->id)->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson(self::URL.'/'.$id)->assertOk();
        $this->getJson(self::URL.'?company_id='.$other[1]->id)->assertForbidden();
    }

    public function test_inactive_employee_cannot_create_or_read_own(): void
    {
        $f = $this->ready();
        $f[2]->employee()->update(['is_active' => false]);
        $this->postJson(self::URL, $this->payload($f))->assertForbidden();
        $this->getJson('/api/v1/maintenance/my-vehicle-loans')->assertForbidden();
    }
}
