<?php
declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Policies\MaintenanceVehicleLoanPolicy;
use App\Domain\Maintenance\Models\MaintenanceUserCompanyScope;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceCompanyScopeTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function officer(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::create(['name' => 'scope-test-'.Str::uuid(), 'guard_name' => 'web']));
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function change(User $target, int $company, User $admin, bool $grant = true, ?string $key = null): array
    {
        return app(ChangeMaintenanceCompanyScope::class)->execute((int) $target->id, $company, $grant,
            'Verified synthetic entitlement', $key ?? (string) Str::uuid(), $admin);
    }

    private function denied(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected HTTP exception.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_grant_revoke_regrant_and_historical_replay(): void
    {
        $f = $this->fixture();
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $pt = (int) $f[1]->id;
        $key = (string) Str::uuid();
        $this->assertFalse($scope->allows($f[2], $pt));
        $first = $this->change($f[2], $pt, $admin, true, $key);
        $this->assertTrue($scope->allows($f[2], $pt));
        $this->change($f[2], $pt, $admin, false);
        $this->assertFalse($scope->allows($f[2], $pt));
        $replay = $this->change($f[2], $pt, $admin, true, $key);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['event']->id, $replay['event']->id);
        $this->assertFalse($scope->allows($f[2], $pt));
        $this->change($f[2], $pt, $admin);
        $this->assertTrue($scope->allows($f[2], $pt));
        $this->assertSame(3, MaintenanceUserCompanyScope::query()->where('user_id', $f[2]->id)->count());
    }

    public function test_scope_administration_requires_permission_and_no_self_grant(): void
    {
        $f = $this->fixture();
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $pt = (int) $f[1]->id;
        $this->denied(403, fn () => $this->change($f[2], $pt, $f[3]));
        $this->denied(403, fn () => $this->change($admin, $pt, $admin));
        $admin->update(['is_active' => false]);
        $this->denied(403, fn () => $this->change($f[2], $pt, $admin));
    }

    public function test_permission_and_scope_are_both_required_and_cross_company_is_denied(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        $loan = $this->loan($f);
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $officer = $this->officer(['maintenance.vehicle-loans.view', 'maintenance.vehicle-loans.approve']);
        $policy = app(MaintenanceVehicleLoanPolicy::class);
        $this->assertFalse($policy->approve($officer, $loan));
        $this->change($officer, (int) $other[1]->id, $admin);
        $this->assertFalse($policy->approve($officer, $loan));
        $this->change($officer, (int) $f[1]->id, $admin);
        $this->assertTrue($policy->approve($officer, $loan));
        $this->assertFalse($policy->handover($officer, $loan));
        $this->change($officer, (int) $f[1]->id, $admin, false);
        $this->assertFalse($policy->approve($officer, $loan));
    }

    public function test_inactive_user_and_deleted_company_fail_closed(): void
    {
        $f = $this->fixture();
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $pt = (int) $f[1]->id;
        $this->change($f[2], $pt, $admin);
        $scope = app(ResolveMaintenanceCompanyScope::class);
        $f[2]->update(['is_active' => false]);
        $this->assertFalse($scope->allows($f[2], $pt));
        $f[2]->update(['is_active' => true]);
        $f[1]->delete();
        $this->assertFalse($scope->allows($f[2], $pt));
    }

    public function test_corrupt_history_fails_closed_and_conflicting_key_is_rejected(): void
    {
        $f = $this->fixture();
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $pt = (int) $f[1]->id;
        $key = (string) Str::uuid();
        $event = $this->change($f[2], $pt, $admin, true, $key)['event'];
        $this->denied(409, fn () => $this->change($f[2], $pt, $admin, false, $key));
        DB::table('maintenance_user_company_scopes')->where('id', $event->id)->update(['sequence_no' => 2]);
        $this->assertFalse(app(ResolveMaintenanceCompanyScope::class)->allows($f[2], $pt));
        $this->denied(409, fn () => $this->change($f[2], $pt, $admin, false));
    }

    public function test_scope_does_not_grant_permissions_or_employee_identity(): void
    {
        $f = $this->fixture();
        $admin = $this->officer(['maintenance.company-scopes.manage']);
        $this->change($f[2], (int) $f[1]->id, $admin);
        $this->assertFalse($f[2]->can('maintenance.vehicle-loans.create'));
        $this->assertFalse(app(MaintenanceVehicleLoanPolicy::class)->create($f[2], (int) $f[1]->id));
    }
}
