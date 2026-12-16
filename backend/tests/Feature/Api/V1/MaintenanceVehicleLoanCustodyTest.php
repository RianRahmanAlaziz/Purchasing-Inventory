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

final class MaintenanceVehicleLoanCustodyTest extends TestCase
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
        $user->givePermissionTo(['maintenance.vehicle-loans.create', 'maintenance.vehicle-loans.view-own', 'maintenance.vehicle-loans.cancel-own']);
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

    private function officer(array $f): User
    {
        $officer = User::factory()->create(['is_active' => true]);
        $officer->assignRole(Role::create(['name' => 'loan-decision-'.Str::uuid(), 'guard_name' => 'web']));
        $officer->givePermissionTo(['maintenance.vehicle-loans.view', 'maintenance.vehicle-loans.approve',
            'maintenance.vehicle-loans.reject', 'maintenance.vehicle-loans.cancel', 'maintenance.vehicle-loans.handover', 'maintenance.vehicle-loans.return']);
        $this->scope($officer, $f, true);
        return $officer;
    }

    private function decision(int $seq = 0): array
    {
        return ['expected_sequence_no' => $seq, 'reason' => 'Verified operational decision', 'idempotency_key' => (string) Str::uuid()];
    }

    private function requestLoan(array $f, ?array $payload = null): int
    {
        Sanctum::actingAs($f[2]);
        return (int) $this->postJson(self::URL, $payload ?? $this->payload($f))->assertCreated()->json('data.id');
    }

    private function approved(array $f): int
    {
        $id = $this->requestLoan($f);
        Sanctum::actingAs($this->officer($f));
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        $this->travel(70)->minutes();
        return $id;
    }

    private function physical(int $seq, string $km): array
    {
        return $this->decision($seq) + ['odometer_km' => $km, 'condition_note' => 'Good condition'];
    }

    public function test_handover_return_and_replay(): void
    {
        $f = $this->ready();
        $id = $this->approved($f);
        $url = self::URL.'/'.$id;
        $p = $this->physical(1, '123.125');
        $this->postJson($url.'/handover', $p)->assertCreated()->assertJsonPath('data.status', 'handed_over');
        $this->postJson($url.'/handover', $p)->assertOk();
        $this->postJson($url.'/return', $this->physical(2, '125.250'))->assertCreated()->assertJsonPath('data.status', 'returned');
        $this->getJson($url)->assertOk()->assertJsonPath('data.distance_km', '2.125');
        $this->assertNull(MaintenanceVehicleLoan::query()->findOrFail($id)->outstanding_asset_id);
    }

    public function test_early_handover_and_lower_return_are_blocked(): void
    {
        $f = $this->ready();
        $id = $this->approved($f);
        $url = self::URL.'/'.$id;
        $this->travelBack();
        $this->postJson($url.'/handover', $this->physical(1, '100'))->assertConflict();
        $this->travel(70)->minutes();
        $this->postJson($url.'/handover', $this->physical(1, '100'))->assertCreated();
        $this->postJson($url.'/return', $this->physical(2, '99'))->assertConflict();
        $this->assertSame('handed_over', MaintenanceVehicleLoan::query()->findOrFail($id)->status);
    }

    public function test_late_return_and_borrower_forbidden(): void
    {
        $f = $this->ready();
        $id = $this->approved($f);
        $url = self::URL.'/'.$id;
        $officer = $this->officer($f);
        Sanctum::actingAs($f[2]);
        $this->postJson($url.'/handover', $this->physical(1, '100'))->assertForbidden();
        Sanctum::actingAs($officer);
        $this->postJson($url.'/handover', $this->physical(1, '100'))->assertCreated();
        $this->travel(4)->hours();
        $this->postJson($url.'/return', $this->physical(2, '101'))->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.returned_late', true);
    }
}
