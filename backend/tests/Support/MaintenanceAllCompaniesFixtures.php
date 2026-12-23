<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Maintenance\Models\MaintenanceCompanyScopeMode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Explicit entitlement fixtures for legacy tests whose scenario requires global PT access. */
trait MaintenanceAllCompaniesFixtures
{
    private ?int $maintenanceScopeFixtureActor = null;

    private array $maintenanceScopeFixtureSubjects = [];

    protected function maintenanceAllCompaniesFixture(User $subject): void
    {
        if (in_array((int) $subject->id, $this->maintenanceScopeFixtureSubjects, true)) {
            return;
        }
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->maintenanceScopeFixtureActor ??= (int) User::factory()->create(['is_active' => false])->id;
        $this->maintenanceScopeFixtureSubjects[] = (int) $subject->id;
        // Historical actor activity is not current authorization. This synthetic
        // ledger fixture represents an audited grant; API/action authorization
        // itself is exercised independently by MaintenanceMultiCompanyAccessTest.
        $event = new MaintenanceCompanyScopeMode;
        $event->forceFill(['user_id' => $subject->id, 'actor_id' => $this->maintenanceScopeFixtureActor,
            'sequence_no' => 1, 'before_mode' => 'selected', 'mode' => 'all',
            'reason' => 'Synthetic explicit global PT entitlement for existing workflow scenario',
            'created_at' => '1970-01-01 00:00:00', 'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid())])->save();
    }

    protected function forgetMaintenanceScopeFixture(int $userId): void
    {
        if (in_array($userId, $this->maintenanceScopeFixtureSubjects, true)) {
            DB::table('maintenance_company_scope_modes')->where('user_id', $userId)
                ->where('actor_id', $this->maintenanceScopeFixtureActor)->delete();
        }
    }

    protected function cleanMaintenanceScopeFixtures(): void
    {
        foreach ($this->maintenanceScopeFixtureSubjects as $id) {
            $this->forgetMaintenanceScopeFixture($id);
        }
        if ($this->maintenanceScopeFixtureActor !== null) {
            DB::table('users')->where('id', $this->maintenanceScopeFixtureActor)->delete();
        }
    }
}
