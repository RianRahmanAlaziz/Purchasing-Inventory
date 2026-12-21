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

final class MaintenanceVehicleLoanDecisionTest extends TestCase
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
            'maintenance.vehicle-loans.reject', 'maintenance.vehicle-loans.cancel']);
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

    public function test_approve_and_exact_replay_then_cancel_releases_reservation(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $officer = $this->officer($f);
        Sanctum::actingAs($officer);
        $p = $this->decision();
        $url = self::URL.'/'.$id;
        $this->postJson($url.'/approve', $p)->assertCreated()->assertJsonPath('data.status', 'approved');
        $this->postJson($url.'/approve', $p)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($url.'/cancel', $this->decision(1))->assertCreated()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($url.'/approve', $p)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('cancelled', MaintenanceVehicleLoan::query()->findOrFail($id)->status);
    }

    public function test_overlap_rejected_adjacent_allowed_and_cancelled_no_longer_blocks(): void
    {
        $f = $this->ready();
        $p = $this->payload($f);
        $first = $this->requestLoan($f, $p);
        $second = $this->requestLoan($f, array_replace($p, ['idempotency_key' => (string) Str::uuid()]));
        $third = $this->requestLoan($f, array_replace($p, ['planned_start_at' => $p['planned_end_at'],
            'planned_end_at' => now('UTC')->addHours(5)->format('Y-m-d\TH:i:sP'), 'idempotency_key' => (string) Str::uuid()]));
        Sanctum::actingAs($this->officer($f));
        $this->postJson(self::URL.'/'.$first.'/approve', $this->decision())->assertCreated();
        $this->postJson(self::URL.'/'.$second.'/approve', $this->decision())->assertConflict();
        $this->postJson(self::URL.'/'.$third.'/approve', $this->decision())->assertCreated();
        $this->postJson(self::URL.'/'.$first.'/cancel', $this->decision(1))->assertCreated();
        $this->postJson(self::URL.'/'.$second.'/approve', $this->decision())->assertCreated();
    }

    public function test_rejection_and_own_requested_cancellation_are_terminal(): void
    {
        $f = $this->ready();
        $first = $this->requestLoan($f);
        $second = $this->requestLoan($f);
        $this->postJson(self::URL.'/'.$first.'/cancel', $this->decision())->assertCreated()->assertJsonPath('data.status', 'cancelled');
        Sanctum::actingAs($this->officer($f));
        $this->postJson(self::URL.'/'.$second.'/reject', $this->decision())->assertCreated()->assertJsonPath('data.status', 'rejected');
        $this->postJson(self::URL.'/'.$second.'/approve', $this->decision())->assertConflict();
    }

    public function test_self_approval_and_cross_company_are_forbidden(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $f[2]->assignRole(Role::create(['name' => 'loan-self-'.Str::uuid(), 'guard_name' => 'web']));
        $f[2]->givePermissionTo(['maintenance.vehicle-loans.view', 'maintenance.vehicle-loans.approve']);
        Sanctum::actingAs($f[2]);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertForbidden();
        $other = $this->ready();
        Sanctum::actingAs($this->officer($other));
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertForbidden();
    }

    public function test_revoked_borrower_scope_blocks_approval_but_own_cancel_remains(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $this->scope($f[2], $f, false);
        Sanctum::actingAs($this->officer($f));
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertConflict();
        Sanctum::actingAs($f[2]);
        $this->postJson(self::URL.'/'.$id.'/cancel', $this->decision())->assertCreated();
    }

    public function test_stale_sequence_spoofing_and_key_conflict(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        Sanctum::actingAs($this->officer($f));
        $url = self::URL.'/'.$id.'/approve';
        $p = $this->decision();
        $this->postJson($url, $p + ['actor_id' => 1])->assertUnprocessable();
        $this->postJson($url, $this->decision(1))->assertConflict();
        $this->postJson($url, $p)->assertCreated();
        $this->postJson($url, array_replace($p, ['reason' => 'Changed reason']))->assertConflict();
        $this->assertSame(1, MaintenanceVehicleLoan::query()->findOrFail($id)->events()->count());
    }
}
