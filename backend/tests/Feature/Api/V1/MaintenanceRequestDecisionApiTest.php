<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceRequestDecisionApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private bool $fixtureReady = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        if (! $this->fixtureReady) {
            foreach ([
                '2026_12_14_090005_register_maintenance_request_review_permission.php',
                '2026_12_14_090006_register_maintenance_request_decision_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('req_decide_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(bool $reviewed = true): array
    {
        $owner = $this->actor(['maintenance.requests.create', ...self::SCOPE,
            'maintenance.requests.approve', 'maintenance.requests.reject']);
        $reviewer = $this->actor([...self::SCOPE, 'maintenance.requests.review',
            'maintenance.requests.approve', 'maintenance.requests.reject']);
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'reported_asset_text' => 'Synthetic asset',
            'description' => 'Synthetic report',
            'idempotency_key' => (string) Str::uuid(),
        ], $owner)['row'];
        $company = Company::query()->create(['name' => 'PT Decision '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'DEC-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        if ($reviewed) {
            app(ReviewMaintenanceRequest::class)->execute((string) $row->id, [
                'asset_id' => (int) $asset->id,
                'reason' => 'Asset verified',
                'idempotency_key' => (string) Str::uuid(),
            ], $reviewer);
        }
        return [$row, $asset, $owner, $reviewer, [
            'reason' => 'Independent decision',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'approve'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    public function test_migration_registers_permissions_without_role_grants(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090006_register_maintenance_request_decision_permissions.php');
        $migration->up();
        foreach (['approve', 'reject'] as $ability) {
            $this->assertDatabaseHas('permissions', ['name' => 'maintenance.requests.'.$ability, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_approve_appends_decision_and_replays_without_changing_original(): void
    {
        [$row, , , , $payload] = $this->fixture();
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve']);
        Sanctum::actingAs($checker);
        $before = $row->getAttributes();
        $first = $this->postJson($this->url($row), $payload)->assertOk()
            ->assertJsonPath('data.to_status', 'approved')->assertJsonPath('meta.replayed', false);
        $second = $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(2, $row->transitions()->count());
        $this->assertDatabaseHas('maintenance_request_transitions', [
            'request_id' => $row->id, 'sequence_no' => 2, 'actor_id' => $checker->id,
            'reviewed_asset_id' => null, 'reviewed_company_id' => null,
            'from_status' => 'reviewed', 'to_status' => 'approved',
        ]);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_reject_is_terminal_and_has_independent_permission(): void
    {
        [$row, , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.reject']));
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->postJson($this->url($row, 'reject'), $payload)->assertOk()->assertJsonPath('data.to_status', 'rejected');
        $this->postJson($this->url($row, 'reject'), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.approve']));
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_guest_and_missing_scope_or_decision_permission_are_denied(): void
    {
        [$row, , , , $payload] = $this->fixture();
        $this->postJson($this->url($row), $payload)->assertUnauthorized();
        $all = [...self::SCOPE, 'maintenance.requests.approve'];
        foreach ($all as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff($all, [$missing]))));
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_requester_and_reviewer_cannot_approve_or_reject(): void
    {
        [$row, , $owner, $reviewer, $payload] = $this->fixture();
        foreach ([$owner, $reviewer] as $actor) {
            Sanctum::actingAs($actor);
            foreach (['approve', 'reject'] as $action) {
                $this->postJson($this->url($row, $action), $payload)->assertForbidden();
            }
        }
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_unreviewed_request_and_missing_request_cannot_be_decided(): void
    {
        [$row, , , , $payload] = $this->fixture(false);
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.approve']));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->postJson('/api/v1/maintenance/requests/0/approve', $payload)->assertNotFound();
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_invalid_input_and_spoofing_are_rejected(): void
    {
        [$row, , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.approve']));
        foreach (['actor_id', 'status', 'asset_id', 'reviewed_company_id'] as $field) {
            $this->postJson($this->url($row), $payload + [$field => 1])->assertUnprocessable();
        }
        $this->postJson($this->url($row), array_replace($payload, ['reason' => ' ']))->assertUnprocessable();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => 'invalid']))->assertUnprocessable();
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_inactive_asset_or_changed_owner_blocks_new_decision(): void
    {
        [$row, $asset, , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.approve', 'maintenance.requests.reject']));
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->url($row, 'reject'), $payload)->assertConflict();
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_replay_conflicts_with_changed_payload_actor_decision_or_new_key(): void
    {
        [$row, , , , $payload] = $this->fixture();
        $permissions = [...self::SCOPE, 'maintenance.requests.approve', 'maintenance.requests.reject'];
        Sanctum::actingAs($this->actor($permissions));
        $this->postJson($this->url($row), $payload)->assertOk();
        $this->postJson($this->url($row), array_replace($payload, ['reason' => 'Changed']))->assertConflict();
        $this->postJson($this->url($row, 'reject'), $payload)->assertConflict();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        Sanctum::actingAs($this->actor($permissions));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_replay_rechecks_permission_and_active_account(): void
    {
        [$row, $asset, , , $payload] = $this->fixture();
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve']);
        Sanctum::actingAs($checker);
        $this->postJson($this->url($row), $payload)->assertOk();
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $checker->revokePermissionTo('maintenance.requests.approve');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $checker->givePermissionTo('maintenance.requests.approve');
        $checker->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_failure_after_insert_rolls_back_and_retry_succeeds(): void
    {
        [$row, , , , $payload] = $this->fixture();
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve']);
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic decision failure');
        });
        try {
            try {
                app(DecideMaintenanceRequest::class)->execute((string) $row->id, 'approved', $payload, $checker);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic decision failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame(1, $row->transitions()->count());
        Sanctum::actingAs($checker);
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
        $this->assertSame(2, $row->transitions()->count());
    }
}
