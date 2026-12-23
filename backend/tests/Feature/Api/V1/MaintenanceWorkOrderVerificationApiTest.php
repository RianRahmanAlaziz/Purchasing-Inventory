<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
use RuntimeException;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceWorkOrderVerificationApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private const ASSIGN = [...self::READ, 'maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies'];

    private const EXECUTE = ['maintenance.work-orders.be-assigned', 'maintenance.work-orders.execute-all-companies',
        'maintenance.work-orders.start', 'maintenance.work-orders.complete'];

    private const VERIFY = [...self::READ, 'maintenance.work-orders.verify-all-companies',
        'maintenance.work-orders.return-for-rework', 'maintenance.work-orders.close'];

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
                '2026_12_14_090013_register_maintenance_work_order_conversion_permission.php',
                '2026_12_14_090014_register_maintenance_work_order_read_permissions.php',
                '2026_12_14_090015_register_maintenance_work_order_assignment_permissions.php',
                '2026_12_14_090017_register_maintenance_work_order_execution_permissions.php',
                '2026_12_14_090019_register_maintenance_work_order_verification_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('wo_verify_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(string $status = 'approved'): array
    {
        $owner = $this->actor(['maintenance.requests.create', 'maintenance.requests.cancel-own', ...self::CONVERT,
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
            'reason' => 'Technical work required',
            'scope_description' => 'Inspect and repair asset',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'convert-to-work-order'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    private const BASE = '/api/v1/maintenance/work-orders';

    private function converted(): array
    {
        [$row, $asset, $owner, , , $payload] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        $result = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $payload, $creator);

        return [$result['work_order'], $row, $asset, $owner, $creator];
    }

    private function payload(User $pic, int $sequence = 0, string $mode = 'internal'): array
    {
        return [
            'assignee_id' => (int) $pic->id, 'expected_sequence_no' => $sequence,
            'planned_at' => '2027-01-05T08:30:00+07:00', 'execution_mode' => $mode,
            'reason' => 'Assign accountable PIC', 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function pic(): User
    {
        return $this->actor(self::EXECUTE);
    }

    private function endpoint(MaintenanceWorkOrder $wo, string $operation = 'start'): string
    {
        return self::BASE.'/'.$wo->id.'/'.$operation;
    }

    private function assigned(string $mode = 'internal', ?User $pic = null): array
    {
        [$wo, $row, $asset] = $this->converted();
        $pic ??= $this->pic();
        $dispatcher = $this->actor(self::ASSIGN);
        app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'assign', $this->payload($pic, 0, $mode), $dispatcher);

        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function executionPayload(int $sequence = 1, bool $complete = false): array
    {
        return [
            'expected_sequence_no' => $sequence, 'reason' => 'Record work activity',
            'idempotency_key' => (string) Str::uuid(),
            ...($complete ? ['actual_work' => 'Inspected and repaired component', 'work_result' => 'Functional test successful'] : []),
        ];
    }

    private function startAs(MaintenanceWorkOrder $wo, User $pic): array
    {
        $payload = $this->executionPayload();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo), $payload)->assertOk();

        return $payload;
    }

    private function completed(?User $pic = null): array
    {
        [$wo, $row, $asset, $pic, $dispatcher] = $this->assigned(pic: $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function verification(int $sequence = 3): array
    {
        return ['expected_sequence_no' => $sequence, 'reason' => 'Independent review result',
            'idempotency_key' => (string) Str::uuid()];
    }

    public function test_permission_definitions_do_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090019_register_maintenance_work_order_verification_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.verify-all-companies', 'maintenance.work-orders.return-for-rework', 'maintenance.work-orders.close'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_independent_close_is_atomic_and_preserves_original_history(): void
    {
        [$wo, $row, $asset] = $this->completed();
        $before = $wo->fresh()->getAttributes();
        $report = $row->fresh()->getAttributes();
        $assetBefore = $asset->fresh()->getAttributes();
        $requestEvents = $row->transitions()->get()->map->getAttributes()->all();
        $workEvents = $wo->events()->get()->map->getAttributes()->all();
        $verifier = $this->actor(self::VERIFY);
        Sanctum::actingAs($verifier);
        $payload = $this->verification();
        $receipt = $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk()
            ->assertJsonPath('data.to_status', 'closed')->assertJsonPath('data.request_status', 'closed')
            ->assertJsonPath('data.sequence_no', 4)->assertJsonPath('meta.replayed', false);
        $before['status'] = 'closed';
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame($report, $row->fresh()->getAttributes());
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($requestEvents, $row->transitions()->limit(3)->get()->map->getAttributes()->all());
        $this->assertSame($workEvents, $wo->events()->limit(3)->get()->map->getAttributes()->all());
        $linked = $row->transitions()->where('sequence_no', 4)->sole();
        $event = $wo->events()->where('sequence_no', 4)->sole();
        $this->assertSame((int) $wo->id, (int) $linked->work_order_id);
        $this->assertSame((int) $verifier->id, (int) $linked->actor_id);
        $this->assertSame($event->fingerprint, $linked->fingerprint);
        $this->assertSame($event->idempotency_key, $linked->idempotency_key);
        $this->assertTrue($event->created_at->equalTo($linked->created_at));
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.closed_at', $receipt->json('data.created_at'));
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame($receipt->json('data'), $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame(4, $row->transitions()->count());
        $this->assertSame(4, $wo->events()->count());
    }

    public function test_rework_and_second_completion_preserve_first_attempt(): void
    {
        [$wo, $row, , $pic] = $this->completed();
        $old = $wo->events()->where('sequence_no', 3)->sole()->getAttributes();
        $verifier = $this->actor(self::VERIFY);
        Sanctum::actingAs($verifier);
        $returned = $this->verification();
        $receipt = $this->postJson($this->endpoint($wo, 'return-for-rework'), $returned)->assertOk()
            ->assertJsonPath('data.to_status', 'in_progress')->assertJsonPath('data.request_status', 'converted_to_work_order');
        $this->assertSame(3, $row->transitions()->count());
        Sanctum::actingAs($pic);
        $second = array_replace($this->executionPayload(4, true), ['work_result' => 'Second attempt accepted for review']);
        $this->postJson($this->endpoint($wo, 'complete'), $second)->assertOk();
        Sanctum::actingAs($verifier);
        $this->postJson($this->endpoint($wo, 'close'), $this->verification(5))->assertOk();
        $this->assertSame($receipt->json('data'), $this->postJson($this->endpoint($wo, 'return-for-rework'), $returned)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame($old, $wo->events()->where('sequence_no', 3)->sole()->getAttributes());
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.completion_count', 2)->assertJsonPath('data.rework_count', 1)
            ->assertJsonPath('data.last_work_result', $second['work_result']);
        $this->assertSame(6, $wo->events()->count());
    }

    public function test_self_verification_forbidden_even_with_full_permissions(): void
    {
        $pic = $this->actor([...self::EXECUTE, ...self::VERIFY]);
        [$wo] = $this->completed($pic);
        Sanctum::actingAs($pic);
        foreach (['close', 'return-for-rework'] as $op) {
            $this->postJson($this->endpoint($wo, $op), $this->verification())->assertForbidden();
        }
        $this->assertSame('completed', $wo->fresh()->status);
        $this->assertSame(3, $wo->events()->count());
    }

    public function test_guest_and_missing_permissions_are_denied(): void
    {
        [$wo] = $this->completed();
        $payload = $this->verification();
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertUnauthorized();
        foreach (array_diff(self::VERIFY, ['maintenance.work-orders.return-for-rework']) as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::VERIFY, [$missing]))));
            $this->postJson($this->endpoint($wo, 'close'), $payload)->assertForbidden();
        }
        Sanctum::actingAs($this->actor(array_values(array_diff(self::VERIFY, ['maintenance.work-orders.return-for-rework']))));
        $this->postJson($this->endpoint($wo, 'return-for-rework'), $payload)->assertForbidden();
    }

    public function test_wrong_state_stale_sequence_and_terminal_close_are_conflicts(): void
    {
        [$wo, $row, , $pic, $dispatcher] = $this->assigned();
        $verifier = $this->actor([...self::VERIFY, 'maintenance.requests.cancel', 'maintenance.requests.resolve-without-wo']);
        Sanctum::actingAs($verifier);
        $this->postJson($this->endpoint($wo, 'close'), $this->verification(1))->assertConflict();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        $this->postJson($this->endpoint($wo, 'return-for-rework'), $this->verification(2))->assertConflict();
        $this->postJson($this->endpoint($wo, 'close'), $this->verification())->assertOk();
        $this->postJson($this->endpoint($wo, 'return-for-rework'), $this->verification(4))->assertConflict();
        $this->postJson($this->endpoint($wo, 'close'), $this->verification(4))->assertConflict();
        $this->postJson($this->url($row, 'cancel'), ['reason' => 'Cancel', 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo, 'complete'), $this->executionPayload(4, true))->assertConflict();
        Sanctum::actingAs($dispatcher);
        $this->postJson($this->endpoint($wo, 'reassign'), $this->payload($pic, 4))->assertConflict();
    }

    public function test_payload_is_strict_and_replay_rechecks_authority(): void
    {
        [$wo, , $asset] = $this->completed();
        $verifier = $this->actor(self::VERIFY);
        Sanctum::actingAs($verifier);
        $payload = $this->verification();
        foreach (['actor_id', 'status', 'closed_at', 'work_result', 'evidence_id'] as $field) {
            $this->postJson($this->endpoint($wo, 'close'), $payload + [$field => 'fake'])->assertUnprocessable();
        }
        foreach ([['expected_sequence_no' => '3'], ['reason' => ' '], ['idempotency_key' => 'invalid']] as $changes) {
            $this->postJson($this->endpoint($wo, 'close'), array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk();
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($this->endpoint($wo, 'close'), array_replace($payload, ['reason' => 'Changed']))->assertConflict();
        $verifier->revokePermissionTo('maintenance.work-orders.close');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertForbidden();
        Sanctum::actingAs($this->actor(self::VERIFY));
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertConflict();
    }

    public function test_inactive_asset_and_owner_change_block_new_verification(): void
    {
        [$wo, , $asset] = $this->completed();
        Sanctum::actingAs($this->actor(self::VERIFY));
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->endpoint($wo, 'close'), $this->verification())->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->endpoint($wo, 'return-for-rework'), $this->verification())->assertConflict();
    }

    public function test_cross_ledger_key_collision_and_inconsistent_closure_are_rejected(): void
    {
        [$wo, $row] = $this->completed();
        Sanctum::actingAs($this->actor(self::VERIFY));
        $key = $row->transitions()->where('sequence_no', 3)->sole()->idempotency_key;
        $this->postJson($this->endpoint($wo, 'close'), array_replace($this->verification(), ['idempotency_key' => $key]))->assertConflict();
        $payload = $this->verification();
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk();
        DB::table('maintenance_request_transitions')->where('request_id', $row->id)->where('sequence_no', 4)
            ->update(['fingerprint' => hash('sha256', 'corrupt fixture')]);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertConflict();
    }

    public function test_failure_after_request_closure_insert_rolls_back_all_and_retry_succeeds(): void
    {
        [$wo, $row] = $this->completed();
        $verifier = $this->actor(self::VERIFY);
        $payload = $this->verification();
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic closure failure');
        });
        try {
            try {
                app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $payload, $verifier);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic closure failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame('completed', $wo->fresh()->status);
        $this->assertSame(3, $wo->events()->count());
        $this->assertSame(3, $row->transitions()->count());
        Sanctum::actingAs($verifier);
        $this->postJson($this->endpoint($wo, 'close'), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
    }
}
