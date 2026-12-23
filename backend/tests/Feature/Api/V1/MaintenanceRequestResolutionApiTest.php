<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Actions\ResolveMaintenanceRequestWithoutWorkOrder;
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

final class MaintenanceRequestResolutionApiTest extends TestCase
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
                '2026_12_14_090007_register_maintenance_request_resolution_permission.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('req_resolve_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(string $status = 'approved'): array
    {
        $owner = $this->actor(['maintenance.requests.create', ...self::SCOPE,
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        $reviewer = $this->actor([...self::SCOPE, 'maintenance.requests.review',
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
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
        if ($status !== 'requested') {
            app(ReviewMaintenanceRequest::class)->execute((string) $row->id, [
                'asset_id' => (int) $asset->id,
                'reason' => 'Asset verified',
                'idempotency_key' => (string) Str::uuid(),
            ], $reviewer);
        }
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve',
            'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        if (in_array($status, ['approved', 'rejected'], true)) {
            app(DecideMaintenanceRequest::class)->execute((string) $row->id, $status, [
                'reason' => 'Independent decision',
                'idempotency_key' => (string) Str::uuid(),
            ], $checker);
        }
        return [$row, $asset, $owner, $reviewer, $checker, [
            'reason' => 'No technical work required',
            'resolution_note' => 'Configuration confirmed; issue resolved by guidance.',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'close-without-wo'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    public function test_migration_registers_permission_without_role_grants(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090007_register_maintenance_request_resolution_permission.php');
        $migration->up();
        $this->assertDatabaseHas('permissions', ['name' => 'maintenance.requests.resolve-without-wo', 'guard_name' => 'web']);
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_close_appends_resolution_and_preserves_original_and_approval(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        $closer = $this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']);
        Sanctum::actingAs($closer);
        $before = $row->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        $first = $this->postJson($this->url($row), $payload)->assertOk()
            ->assertJsonPath('data.to_status', 'closed_without_wo')->assertJsonPath('meta.replayed', false)
            ->assertJsonMissingPath('data.resolution_note')->assertJsonMissingPath('data.reason');
        $second = $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->limit(2)->get()->map->getAttributes()->all());
        $this->assertSame(3, $row->transitions()->count());
        $this->assertDatabaseHas('maintenance_request_transitions', [
            'request_id' => $row->id, 'sequence_no' => 3, 'actor_id' => $closer->id,
            'from_status' => 'approved', 'to_status' => 'closed_without_wo',
            'reason' => $payload['reason'], 'resolution_note' => $payload['resolution_note'],
            'reviewed_asset_id' => null, 'reviewed_company_id' => null,
        ]);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()
            ->assertJsonPath('data.status', 'closed_without_wo');
    }

    public function test_guest_missing_permission_and_missing_scope_are_denied(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        $this->postJson($this->url($row), $payload)->assertUnauthorized();
        $all = [...self::SCOPE, 'maintenance.requests.resolve-without-wo'];
        foreach ($all as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff($all, [$missing]))));
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_requester_cannot_close_own_report_even_with_permission(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture();
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_authorized_reviewer_or_approver_can_resolve_after_independent_approval(): void
    {
        foreach ([3, 4] as $index) {
            $fixture = $this->fixture();
            Sanctum::actingAs($fixture[$index]);
            $this->postJson($this->url($fixture[0]), $fixture[5])->assertOk();
            $this->assertSame(3, $fixture[0]->transitions()->count());
        }
    }

    public function test_unapproved_rejected_and_missing_requests_cannot_close(): void
    {
        $closer = $this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']);
        foreach (['requested' => 0, 'reviewed' => 1, 'rejected' => 2] as $status => $count) {
            [$row, , , , , $payload] = $this->fixture($status);
            Sanctum::actingAs($closer);
            $this->postJson($this->url($row), $payload)->assertConflict();
            $this->assertSame($count, $row->transitions()->count());
        }
        $this->postJson('/api/v1/maintenance/requests/0/close-without-wo', $payload)->assertNotFound();
    }

    public function test_strict_input_requires_reason_resolution_and_uuid(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']));
        foreach (['actor_id', 'status', 'asset_id', 'reviewed_company_id'] as $field) {
            $this->postJson($this->url($row), $payload + [$field => 1])->assertUnprocessable();
        }
        foreach (['reason', 'resolution_note'] as $field) {
            $this->postJson($this->url($row), array_replace($payload, [$field => ' ']))->assertUnprocessable();
            $this->postJson($this->url($row), array_diff_key($payload, [$field => true]))->assertUnprocessable();
        }
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => 'invalid']))->assertUnprocessable();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_inactive_asset_and_changed_owner_block_new_closure(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']));
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_replay_conflicts_with_changed_payload_actor_or_new_key(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        $permissions = [...self::SCOPE, 'maintenance.requests.resolve-without-wo'];
        Sanctum::actingAs($this->actor($permissions));
        $this->postJson($this->url($row), $payload)->assertOk();
        foreach (['reason', 'resolution_note'] as $field) {
            $this->postJson($this->url($row), array_replace($payload, [$field => 'Changed']))->assertConflict();
        }
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        Sanctum::actingAs($this->actor($permissions));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(3, $row->transitions()->count());
    }

    public function test_replay_reauthorizes_and_does_not_recertify_asset_activity(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $closer = $this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']);
        Sanctum::actingAs($closer);
        $this->postJson($this->url($row), $payload)->assertOk();
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $closer->revokePermissionTo('maintenance.requests.resolve-without-wo');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $closer->givePermissionTo('maintenance.requests.resolve-without-wo');
        $closer->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(3, $row->transitions()->count());
    }

    public function test_failure_after_insert_rolls_back_and_retry_succeeds(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        $closer = $this->actor([...self::SCOPE, 'maintenance.requests.resolve-without-wo']);
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic resolution failure');
        });
        try {
            try {
                app(ResolveMaintenanceRequestWithoutWorkOrder::class)->execute((string) $row->id, $payload, $closer);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic resolution failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame(2, $row->transitions()->count());
        Sanctum::actingAs($closer);
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
        $this->assertSame(3, $row->transitions()->count());
    }
}
