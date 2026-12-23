<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\CancelMaintenanceRequest;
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

final class MaintenanceRequestCancellationApiTest extends TestCase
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
                '2026_12_14_090009_register_maintenance_request_cancellation_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('req_cancel_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(string $status = 'approved'): array
    {
        $owner = $this->actor(['maintenance.requests.create', 'maintenance.requests.cancel-own', ...self::SCOPE,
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
            'reason' => 'Request no longer required',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'cancel'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    public function test_permission_migration_registers_definitions_without_grants(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090009_register_maintenance_request_cancellation_permissions.php');
        $migration->up();
        foreach (['cancel-own', 'cancel'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => 'maintenance.requests.'.$name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_owner_can_cancel_requested_and_replay_without_asset_scope(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture('requested');
        $owner->syncPermissions(['maintenance.requests.view', 'maintenance.requests.cancel-own']);
        Sanctum::actingAs($owner);
        $before = $row->getAttributes();
        $first = $this->postJson($this->url($row), $payload)->assertOk()
            ->assertJsonPath('data.from_status', 'requested')->assertJsonPath('data.to_status', 'cancelled')
            ->assertJsonPath('meta.replayed', false)->assertJsonMissingPath('data.reason');
        $second = $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(1, $row->transitions()->count());
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_global_officer_can_cancel_each_preconversion_state(): void
    {
        $officer = $this->actor([...self::SCOPE, 'maintenance.requests.cancel']);
        foreach (['requested' => 1, 'reviewed' => 2, 'approved' => 3] as $state => $sequence) {
            [$row, , , , , $payload] = $this->fixture($state);
            Sanctum::actingAs($officer);
            $previous = $row->transitions()->get()->map->getAttributes()->all();
            $this->postJson($this->url($row), $payload)->assertOk()
                ->assertJsonPath('data.from_status', $state)->assertJsonPath('data.sequence_no', $sequence);
            $this->assertSame($previous, $row->transitions()->get()->take($sequence - 1)->map->getAttributes()->all());
            $this->assertDatabaseHas('maintenance_request_transitions', [
                'request_id' => $row->id, 'sequence_no' => $sequence, 'to_status' => 'cancelled',
                'actor_id' => $officer->id, 'reason' => $payload['reason'],
                'reviewed_asset_id' => null, 'reviewed_company_id' => null, 'resolution_note' => null,
            ]);
            $this->assertSame($sequence, $row->transitions()->count());
        }
    }

    public function test_owner_cannot_cancel_after_review_even_with_global_permission(): void
    {
        foreach (['reviewed', 'approved'] as $state) {
            [$row, , $owner, , , $payload] = $this->fixture($state);
            $owner->givePermissionTo('maintenance.requests.cancel');
            Sanctum::actingAs($owner);
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
    }

    public function test_guest_missing_scope_and_own_idor_are_denied(): void
    {
        [$row, , , , , $payload] = $this->fixture('requested');
        $this->postJson($this->url($row), $payload)->assertUnauthorized();
        $all = [...self::SCOPE, 'maintenance.requests.cancel'];
        foreach ($all as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff($all, [$missing]))));
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
        Sanctum::actingAs($this->actor(['maintenance.requests.view', 'maintenance.requests.cancel-own']));
        $this->postJson($this->url($row), $payload)->assertNotFound();
        Sanctum::actingAs($this->actor(['maintenance.requests.cancel-own']));
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_rejected_closed_and_cancelled_are_terminal(): void
    {
        $officer = $this->actor([...self::SCOPE, 'maintenance.requests.cancel']);
        [$rejected, , , , , $payload] = $this->fixture('rejected');
        Sanctum::actingAs($officer);
        $this->postJson($this->url($rejected), $payload)->assertConflict();
        [$closed, , , , $checker, $payload] = $this->fixture();
        app(ResolveMaintenanceRequestWithoutWorkOrder::class)->execute((string) $closed->id, [
            'reason' => 'No work needed', 'resolution_note' => 'Resolved', 'idempotency_key' => (string) Str::uuid(),
        ], $checker);
        $this->postJson($this->url($closed), $payload)->assertConflict();
        [$row, , , , , $payload] = $this->fixture();
        $this->postJson($this->url($row), $payload)->assertOk();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->assertSame(3, $row->transitions()->count());
    }

    public function test_cancelled_request_cannot_be_reviewed_approved_or_resolved(): void
    {
        [$row, $asset, $owner, , , $payload] = $this->fixture('requested');
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertOk();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.review',
            'maintenance.requests.approve', 'maintenance.requests.resolve-without-wo']));
        $this->postJson($this->url($row, 'review'), [
            'asset_id' => (int) $asset->id, 'reason' => 'Review', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->postJson($this->url($row, 'approve'), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($this->url($row, 'close-without-wo'), [
            'reason' => 'Close', 'resolution_note' => 'Resolved', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_invalid_payload_is_rejected(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture('requested');
        Sanctum::actingAs($owner);
        foreach (['actor_id', 'status', 'resolution_note', 'company_id'] as $field) {
            $this->postJson($this->url($row), $payload + [$field => 1])->assertUnprocessable();
        }
        $this->postJson($this->url($row), array_replace($payload, ['reason' => ' ']))->assertUnprocessable();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => 'invalid']))->assertUnprocessable();
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_replay_conflict_and_revocation(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture('requested');
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertOk();
        $this->postJson($this->url($row), array_replace($payload, ['reason' => 'Changed']))->assertConflict();
        $owner->revokePermissionTo('maintenance.requests.cancel-own');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.cancel']));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(1, $row->transitions()->count());
    }

    public function test_officer_can_cancel_inactive_asset_report_without_mutating_master(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $asset->forceFill(['is_active' => false])->save();
        // Compare two database-hydrated snapshots, including nullable columns,
        // database defaults and the stored representation of the boolean.
        $before = $asset->fresh()->getAttributes();
        Sanctum::actingAs($this->actor([...self::SCOPE, 'maintenance.requests.cancel']));
        $this->postJson($this->url($row), $payload)->assertOk();
        $this->assertSame($before, $asset->fresh()->getAttributes());
    }

    public function test_failure_after_insert_rolls_back_and_retry_succeeds(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture('requested');
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic cancellation failure');
        });
        try {
            try {
                app(CancelMaintenanceRequest::class)->execute((string) $row->id, $payload, $owner);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic cancellation failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame(0, $row->transitions()->count());
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
        $this->assertSame(1, $row->transitions()->count());
    }
}
