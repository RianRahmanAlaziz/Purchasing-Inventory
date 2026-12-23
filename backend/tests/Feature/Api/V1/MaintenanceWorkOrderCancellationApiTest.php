<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\CancelMaintenanceWorkOrder;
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

final class MaintenanceWorkOrderCancellationApiTest extends TestCase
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

    private const CANCEL = [...self::READ, 'maintenance.work-orders.cancel', 'maintenance.work-orders.cancel-all-companies'];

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
                '2026_12_14_090021_register_maintenance_work_order_cancellation_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('wo_cancel_'.Str::lower(Str::random(12)), 'web'));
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

    private function cancellation(int $seq = 0): array
    {
        return ['expected_sequence_no' => $seq, 'reason' => 'Cancel unstarted work', 'idempotency_key' => (string) Str::uuid()];
    }

    private function replacement(): array
    {
        return ['reason' => 'Replacement needed', 'scope_description' => 'Revised scope', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_permission_definitions_do_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090021_register_maintenance_work_order_cancellation_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.cancel', 'maintenance.work-orders.cancel-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_draft_cancellation_returns_request_to_approved_and_preserves_history(): void
    {
        [$wo, $row, $asset] = $this->converted();
        $before = $wo->fresh()->getAttributes();
        $report = $row->fresh()->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        $assetBefore = $asset->fresh()->getAttributes();
        Sanctum::actingAs($this->actor(self::CANCEL));
        $payload = $this->cancellation();
        $first = $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertOk()
            ->assertJsonPath('data.to_status', 'cancelled')->assertJsonPath('data.request_status', 'approved')
            ->assertJsonPath('data.request_sequence_no', 4)->assertJsonPath('meta.replayed', false);
        $before['status'] = 'cancelled';
        $before['non_cancelled_request_id'] = null;
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame($report, $row->fresh()->getAttributes());
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->limit(3)->get()->map->getAttributes()->all());
        $this->assertSame($wo->events()->sole()->fingerprint, $row->transitions()->where('sequence_no', 4)->sole()->fingerprint);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame($first->json('data'), $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_repeated_replacements_close_with_dynamic_sequence_and_keep_original_receipts(): void
    {
        [$row, , , , , $original] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        $officer = $this->actor([...self::CANCEL, ...self::VERIFY, ...self::ASSIGN]);
        $first = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $original, $creator)['work_order'];
        $pic = $this->pic();
        $assignment = $this->payload($pic);
        app(AssignMaintenanceWorkOrder::class)->execute((string) $first->id, 'assign', $assignment, $officer);
        $cancel = $this->cancellation(1);
        app(CancelMaintenanceWorkOrder::class)->execute((string) $first->id, $cancel, $officer);
        $second = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $this->replacement(), $creator)['work_order'];
        app(CancelMaintenanceWorkOrder::class)->execute((string) $second->id, $this->cancellation(), $officer);
        $third = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $this->replacement(), $creator)['work_order'];
        $this->assertSame(3, $row->workOrders()->count());
        $this->assertSame(1, $row->workOrders()->where('status', '!=', 'cancelled')->count());
        $this->assertNotSame($first->work_order_no, $second->work_order_no);
        $this->assertNotSame($second->work_order_no, $third->work_order_no);
        $this->assertSame($first->id, app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $original, $creator)['work_order']->id);
        $this->assertTrue(app(CancelMaintenanceWorkOrder::class)->execute((string) $first->id, $cancel, $officer)['replayed']);
        $this->assertTrue(app(AssignMaintenanceWorkOrder::class)->execute((string) $first->id, 'assign', $assignment, $officer)['replayed']);
        app(AssignMaintenanceWorkOrder::class)->execute((string) $third->id, 'assign', $this->payload($pic), $officer);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $third->id, 'start', $this->executionPayload(), $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $third->id, 'complete', $this->executionPayload(2, true), $pic);
        Sanctum::actingAs($officer);
        $close = $this->verification();
        $this->postJson($this->endpoint($third, 'close'), $close)->assertOk();
        $this->postJson($this->endpoint($third, 'close'), $close)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.sequence_no', 8);
        foreach ([$first, $second] as $old) {
            $this->getJson(self::BASE.'/'.$old->id)->assertOk()->assertJsonPath('data.status', 'cancelled');
        }
        $this->getJson(self::BASE.'/'.$third->id)->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame(range(1, 8), $row->transitions()->pluck('sequence_no')->all());
    }

    public function test_guest_missing_permission_and_pic_are_forbidden(): void
    {
        [$wo, , , $pic] = $this->assigned();
        $payload = $this->cancellation(1);
        $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertUnauthorized();
        foreach (self::CANCEL as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::CANCEL, [$missing]))));
            $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertForbidden();
        }
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertForbidden();
    }

    public function test_started_completed_reworked_and_closed_cannot_cancel(): void
    {
        [$wo, , , $pic] = $this->assigned();
        $officer = $this->actor([...self::CANCEL, ...self::VERIFY]);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        Sanctum::actingAs($officer);
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(2))->assertConflict();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(3))->assertConflict();
        $this->postJson($this->endpoint($wo, 'return-for-rework'), $this->verification())->assertOk();
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(4))->assertConflict();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(4, true), $pic);
        $this->postJson($this->endpoint($wo, 'close'), $this->verification(5))->assertOk();
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(6))->assertConflict();
    }

    public function test_stale_sequence_and_cancelled_order_cannot_start_or_reassign(): void
    {
        [$wo, , , $pic, $dispatcher] = $this->assigned();
        Sanctum::actingAs($this->actor(self::CANCEL));
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation())->assertConflict();
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(1))->assertOk();
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation(2))->assertConflict();
        Sanctum::actingAs($dispatcher);
        $this->postJson($this->endpoint($wo, 'reassign'), $this->payload($this->pic(), 2))->assertConflict();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo), $this->executionPayload(2))->assertConflict();
    }

    public function test_cancellation_releases_inactive_asset_but_replacement_revalidates_owner(): void
    {
        [$wo, $row, $asset] = $this->converted();
        $asset->forceFill(['is_active' => false])->save();
        Sanctum::actingAs($this->actor([...self::CANCEL, ...self::CONVERT]));
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation())->assertOk();
        $this->postJson($this->url($row), $this->replacement())->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->url($row), $this->replacement())->assertConflict();
    }

    public function test_strict_payload_key_conflicts_and_revocation(): void
    {
        [$wo, $row] = $this->converted();
        $officer = $this->actor(self::CANCEL);
        Sanctum::actingAs($officer);
        $payload = $this->cancellation();
        foreach (['actor_id', 'status', 'cancelled_at', 'request_id'] as $field) {
            $this->postJson($this->endpoint($wo, 'cancel'), $payload + [$field => 'fake'])->assertUnprocessable();
        }
        foreach ([['expected_sequence_no' => '0'], ['reason' => ' '], ['idempotency_key' => 'invalid']] as $changes) {
            $this->postJson($this->endpoint($wo, 'cancel'), array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->postJson($this->endpoint($wo, 'cancel'), array_replace($payload, ['idempotency_key' => $row->transitions()->where('sequence_no', 3)->sole()->idempotency_key]))->assertConflict();
        $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertOk();
        $this->postJson($this->endpoint($wo, 'cancel'), array_replace($payload, ['reason' => 'Changed']))->assertConflict();
        $officer->revokePermissionTo('maintenance.work-orders.cancel');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertForbidden();
    }

    public function test_request_terminal_actions_after_cancelled_predecessor(): void
    {
        foreach (['cancel', 'close-without-wo'] as $op) {
            [$wo, $row] = $this->converted();
            Sanctum::actingAs($this->actor([...self::CANCEL, 'maintenance.requests.cancel', 'maintenance.requests.resolve-without-wo']));
            $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation())->assertOk();
            $payload = ['reason' => 'No work necessary', 'idempotency_key' => (string) Str::uuid()];
            if ($op === 'close-without-wo') {
                $payload['resolution_note'] = 'Issue resolved by guidance';
            }
            $this->postJson($this->url($row, $op), $payload)->assertOk();
            $this->postJson($this->url($row, $op), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
            $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', $op === 'cancel' ? 'cancelled' : 'closed_without_wo');
            $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'cancelled');
            $this->assertSame(5, $row->transitions()->count());
        }
    }

    public function test_rollback_after_request_return_insert(): void
    {
        [$wo, $row] = $this->converted();
        $officer = $this->actor(self::CANCEL);
        $payload = $this->cancellation();
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic WO cancellation failure');
        });
        try {
            try {
                app(CancelMaintenanceWorkOrder::class)->execute((string) $wo->id, $payload, $officer);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic WO cancellation failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame('draft', $wo->fresh()->status);
        $this->assertSame(0, $wo->events()->count());
        $this->assertSame(3, $row->transitions()->count());
        Sanctum::actingAs($officer);
        $this->postJson($this->endpoint($wo, 'cancel'), $payload)->assertOk()->assertJsonPath('meta.replayed', false);
    }

    public function test_corrupt_predecessor_blocks_replacement_and_reads(): void
    {
        [$wo, $row] = $this->converted();
        Sanctum::actingAs($this->actor([...self::CANCEL, ...self::CONVERT]));
        $this->postJson($this->endpoint($wo, 'cancel'), $this->cancellation())->assertOk();
        DB::table('maintenance_request_transitions')->where('request_id', $row->id)->where('sequence_no', 4)
            ->update(['fingerprint' => hash('sha256', 'corrupt fixture')]);
        $this->postJson($this->url($row), $this->replacement())->assertConflict();
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->getJson(self::BASE.'/'.$wo->id)->assertOk()->assertJsonPath('data.status', 'unknown');
    }
}
