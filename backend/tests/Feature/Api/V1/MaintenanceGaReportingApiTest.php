<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceGaReportingApiTest extends TestCase
{
    use DatabaseTransactions;

    private const DASHBOARD = '/api/v1/maintenance/ga-dashboard';

    private const AUDIT = '/api/v1/maintenance/ga-reports/audit';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());

        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );

        app(ModulePermissionRegistrar::class)->register([
            'maintenance.ga-dashboard.view',
            'maintenance.ga-reports.view',
            'maintenance.ga-reports.export',
            'maintenance.company-scopes.manage',
        ]);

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

        $user->assignRole(Role::create([
            'name' => 'ga-report-'.Str::uuid(),
            'guard_name' => 'web',
        ]));

        $user->givePermissionTo($permissions);

        return $user;
    }

    private function fixture(): array
    {
        $company = Company::query()->create([
            'name' => 'PT GA Report '.Str::random(10),
        ]);

        $other = Company::query()->create([
            'name' => 'PT Other Report '.Str::random(10),
        ]);

        $admin = $this->actor([
            'maintenance.company-scopes.manage',
        ]);

        $manager = $this->actor([
            'maintenance.ga-dashboard.view',
            'maintenance.ga-reports.view',
            'maintenance.ga-reports.export',
        ]);

        app(ChangeMaintenanceCompanyScope::class)->execute(
            $manager->id,
            $company->id,
            true,
            'Verified report scope',
            (string) Str::uuid(),
            $admin
        );

        return [$company, $other, $manager, $admin];
    }

    private function facility(
        Company $company,
        User $actor,
        string $location
    ): int {
        $id = DB::table('maintenance_facility_checks')->insertGetId([
            'check_no' => 'FC-'.Str::ulid(),
            'company_id' => $company->id,
            'asset_id' => null,
            'assigned_to' => $actor->id,
            'created_by' => $actor->id,
            'check_type' => 'cleanliness',
            'location' => $location,
            'scheduled_on' => '2026-12-21',
            'period_start' => '2026-12-21',
            'period_end' => '2026-12-27',
            'checklist' => json_encode(['Periksa kebersihan']),
            'status' => 'completed',
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid()),
            'created_at' => '2026-12-01 08:00:00',
        ]);

        DB::table('maintenance_facility_check_events')->insert([
            'check_id' => $id,
            'actor_id' => $actor->id,
            'event_type' => 'complete',
            'results' => json_encode([
                ['item_no' => 1, 'outcome' => 'pass', 'note' => ''],
            ]),
            'reason' => null,
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid()),
            'created_at' => '2026-12-15 08:00:00',
        ]);

        return $id;
    }

    private function params(Company $company): string
    {
        return '?company_id='.$company->id
            .'&date_from=2026-12-01&date_to=2026-12-31';
    }

    public function test_guest_dashboard_is_unauthorized(): void
    {
        $this->getJson(self::DASHBOARD)->assertUnauthorized();
    }

    public function test_dashboard_is_scoped_and_read_only(): void
    {
        [$company, $other, $manager] = $this->fixture();

        $this->facility($company, $manager, 'Own facility');
        $this->facility($other, $manager, 'Other facility');

        Sanctum::actingAs($manager);

        $before = DB::table('maintenance_facility_check_events')->count();

        $this->getJson(self::DASHBOARD.$this->params($company))
            ->assertOk()
            ->assertJsonPath('data.company_id', $company->id)
            ->assertJsonPath('data.facility.completed', 1);

        $this->assertSame(
            $before,
            DB::table('maintenance_facility_check_events')->count()
        );

        $this->getJson(self::DASHBOARD.$this->params($other))
            ->assertForbidden();
    }

    public function test_audit_scope_and_period_filter(): void
    {
        [$company, $other, $manager] = $this->fixture();

        $id = $this->facility($company, $manager, 'Own facility');
        $this->facility($other, $manager, 'Other facility');

        Sanctum::actingAs($manager);

        $this->getJson(
            self::AUDIT.$this->params($company).'&module=facility'
        )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject_id', $id)
            ->assertJsonPath('data.0.before_value', 'scheduled')
            ->assertJsonPath('data.0.after_value', 'completed');

        $this->getJson(
            self::AUDIT.'?company_id='.$company->id
                .'&date_from=2026-11-01&date_to=2026-11-30&module=facility'
        )
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson(self::AUDIT.$this->params($other))
            ->assertForbidden();
    }

    public function test_export_requires_explicit_permission(): void
    {
        [$company,, $manager] = $this->fixture();

        $manager->revokePermissionTo('maintenance.ga-reports.export');

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($manager->fresh());

        $this->getJson(self::DASHBOARD.$this->params($company))
            ->assertOk();

        $this->getJson(self::DASHBOARD.'/export'.$this->params($company))
            ->assertForbidden();

        $this->getJson(self::AUDIT.'/export'.$this->params($company))
            ->assertForbidden();
    }

    public function test_audit_csv_is_private_and_does_not_expose_secrets(): void
    {
        [$company,, $manager] = $this->fixture();

        $this->facility($company, $manager, 'Own facility');

        Sanctum::actingAs($manager);

        $response = $this->get(
            self::AUDIT.'/export'.$this->params($company).'&module=facility'
        )->assertOk();

        $this->assertStringContainsString(
            'text/csv',
            $response->headers->get('Content-Type')
        );

        $content = $response->getContent();

        $this->assertStringContainsString('completed', $content);
        $this->assertStringNotContainsString('idempotency_key', $content);
        $this->assertStringNotContainsString('fingerprint', $content);
        $this->assertStringNotContainsString('storage_key', $content);
    }

    public function test_invalid_report_period_is_rejected(): void
    {
        [$company,, $manager] = $this->fixture();

        Sanctum::actingAs($manager);

        $this->getJson(
            self::AUDIT.'?company_id='.$company->id
                .'&date_from=2026-01-01&date_to=2027-12-31'
        )->assertUnprocessable();
    }

    public function test_integrity_audit_detects_invalid_facility_history(): void
    {
        [$company,, $manager] = $this->fixture();

        $id = $this->facility($company, $manager, 'Synthetic audit');

        DB::table('maintenance_facility_checks')
            ->where('id', $id)
            ->update(['status' => 'scheduled']);

        $this->artisan('maintenance:audit')
            ->expectsOutput('facility_history: '.$id)
            ->assertExitCode(1);

        $this->assertDatabaseHas('maintenance_facility_checks', [
            'id' => $id,
            'status' => 'scheduled',
        ]);
    }

    public function test_company_lookup_requires_authentication_and_dashboard_permission(): void
    {
        $this->getJson(self::DASHBOARD.'/companies')->assertUnauthorized();
        Sanctum::actingAs($this->actor([]));
        $this->getJson(self::DASHBOARD.'/companies')->assertForbidden();
    }

    public function test_company_lookup_uses_scope_ledger_and_permission_revocation(): void
    {
        [$company, $other, $manager, $admin] = $this->fixture();
        Sanctum::actingAs($manager);
        $this->getJson(self::DASHBOARD.'/companies')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'message' => 'Request successful', 'data' => [
                ['id' => $company->id, 'name' => $company->name],
            ], 'meta' => ['maintenance_scope_mode' => 'selected']]);
        app(ChangeMaintenanceCompanyScope::class)->execute(
            $manager->id, $company->id, false, 'Revoke reporting access', (string) Str::uuid(), $admin
        );
        $this->getJson(self::DASHBOARD.'/companies')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::DASHBOARD.$this->params($company))->assertForbidden();
        $manager->revokePermissionTo('maintenance.ga-dashboard.view');
        Sanctum::actingAs($manager->fresh());
        $this->getJson(self::DASHBOARD.'/companies')->assertForbidden();
    }

    public function test_super_admin_without_explicit_maintenance_scope_sees_active_companies(): void
    {
        $manager = $this->actor(['maintenance.ga-dashboard.view']);
        $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
        $company = Company::create(['name' => 'Super Admin default scope']);
        Sanctum::actingAs($manager);
        $this->getJson(self::DASHBOARD.'/companies')->assertOk()->assertJsonFragment(['id' => $company->id, 'name' => $company->name]);
    }
}
