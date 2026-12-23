<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Actions\ResolveMaintenanceRequestWithoutWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use Carbon\CarbonImmutable;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceRequestConversionApiTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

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
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('req_convert_'.Str::lower(Str::random(12)), 'web'));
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

    public function test_migration_defines_permissions_without_role_grants(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090013_register_maintenance_work_order_conversion_permission.php');
        $migration->up();
        foreach (['maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_conversion_creates_one_draft_and_preserves_approval_and_original(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $officer = $this->actor(self::CONVERT);
        Sanctum::actingAs($officer);
        $before = $row->fresh()->getAttributes();
        $history = $row->transitions()->get()->map->getAttributes()->all();
        $first = $this->postJson($this->url($row), $payload)->assertCreated()
            ->assertJsonPath('data.to_status', 'converted_to_work_order')
            ->assertJsonPath('data.work_order_status', 'draft')->assertJsonPath('meta.replayed', false)
            ->assertJsonMissingPath('data.scope_description')->assertJsonMissingPath('data.reason');
        $wo = $row->workOrders()->sole();
        $this->assertSame((int) $wo->id, $first->json('data.work_order_id'));
        $this->assertSame('corrective', $wo->work_type);
        $this->assertSame((int) $asset->id, (int) $wo->asset_id);
        $this->assertSame((int) $asset->company_id, (int) $wo->company_id);
        $this->assertSame((int) $officer->id, (int) $wo->created_by);
        $this->assertSame(0, $wo->events()->count());
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame($history, $row->transitions()->limit(2)->get()->map->getAttributes()->all());
        $this->assertSame(3, $row->transitions()->count());
        $this->assertSame($wo->id, $row->transitions()->where('sequence_no', 3)->sole()->workOrder->id);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()
            ->assertJsonPath('data.status', 'converted_to_work_order');
        $second = $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame(1, $row->workOrders()->count());
    }

    public function test_missing_permission_scope_guest_and_requester_are_denied(): void
    {
        [$row, , $owner, , , $payload] = $this->fixture();
        $this->postJson($this->url($row), $payload)->assertUnauthorized();
        foreach (self::CONVERT as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::CONVERT, [$missing]))));
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(0, $row->workOrders()->count());
        $this->assertSame(2, $row->transitions()->count());
    }

    public function test_only_approved_requests_can_convert(): void
    {
        $officer = $this->actor(self::CONVERT);
        foreach (['requested', 'reviewed', 'rejected'] as $status) {
            [$row, , , , , $payload] = $this->fixture($status);
            Sanctum::actingAs($officer);
            $this->postJson($this->url($row), $payload)->assertConflict();
            $this->assertSame(0, $row->workOrders()->count());
        }
        $this->postJson('/api/v1/maintenance/requests/0/convert-to-work-order', $payload)->assertNotFound();
    }

    public function test_cancelled_and_closed_without_wo_requests_cannot_convert(): void
    {
        $officer = $this->actor([...self::CONVERT, 'maintenance.requests.cancel', 'maintenance.requests.resolve-without-wo']);
        [$cancelled, , , , , $payload] = $this->fixture();
        Sanctum::actingAs($officer);
        $this->postJson($this->url($cancelled, 'cancel'), [
            'reason' => 'Cancelled', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
        $this->postJson($this->url($cancelled), $payload)->assertConflict();
        [$closed, , , , , $payload] = $this->fixture();
        $this->postJson($this->url($closed, 'close-without-wo'), [
            'reason' => 'No work required', 'resolution_note' => 'Resolved', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
        $this->postJson($this->url($closed), $payload)->assertConflict();
        $this->assertSame(0, $cancelled->workOrders()->count());
        $this->assertSame(0, $closed->workOrders()->count());
    }

    public function test_conversion_blocks_new_cancel_close_and_second_conversion(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor([...self::CONVERT, 'maintenance.requests.cancel', 'maintenance.requests.resolve-without-wo']));
        $this->postJson($this->url($row), $payload)->assertCreated();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($this->url($row, 'cancel'), [
            'reason' => 'Cancel', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->postJson($this->url($row, 'close-without-wo'), [
            'reason' => 'Close', 'resolution_note' => 'Resolved', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->assertSame(1, $row->workOrders()->count());
        $this->assertSame(3, $row->transitions()->count());
    }

    public function test_strict_payload_rejects_spoofed_identity_status_and_type(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor(self::CONVERT));
        foreach (['asset_id', 'company_id', 'created_by', 'status', 'work_type', 'request_id'] as $field) {
            $this->postJson($this->url($row), $payload + [$field => 1])->assertUnprocessable();
        }
        foreach (['reason', 'scope_description'] as $field) {
            $this->postJson($this->url($row), array_replace($payload, [$field => ' ']))->assertUnprocessable();
            $this->postJson($this->url($row), array_diff_key($payload, [$field => true]))->assertUnprocessable();
        }
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => 'invalid']))->assertUnprocessable();
        $this->assertSame(0, $row->workOrders()->count());
    }

    public function test_inactive_asset_and_changed_owner_block_conversion(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor(self::CONVERT));
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertConflict();
        $company = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $company->id])->save();
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(0, $row->workOrders()->count());
    }

    public function test_replay_checks_current_permission_and_canonical_payload(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $officer = $this->actor(self::CONVERT);
        Sanctum::actingAs($officer);
        $this->postJson($this->url($row), $payload)->assertCreated();
        foreach (['reason', 'scope_description'] as $field) {
            $this->postJson($this->url($row), array_replace($payload, [$field => 'Changed']))->assertConflict();
        }
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $officer->revokePermissionTo('maintenance.work-orders.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $officer->givePermissionTo('maintenance.work-orders.create');
        $officer->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertForbidden();
        Sanctum::actingAs($this->actor(self::CONVERT));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(1, $row->workOrders()->count());
    }

    public function test_cross_request_and_cross_operation_key_conflict(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        [$other, , , , , $otherPayload] = $this->fixture();
        Sanctum::actingAs($this->actor(self::CONVERT));
        $decision = $row->transitions()->where('sequence_no', 2)->sole();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => $decision->idempotency_key]))->assertConflict();
        $this->postJson($this->url($row), $payload)->assertCreated();
        $this->postJson($this->url($other), array_replace($otherPayload, ['idempotency_key' => $payload['idempotency_key']]))->assertConflict();
        $this->assertSame(0, $other->workOrders()->count());
    }

    public function test_orphan_work_order_blocks_conversion_and_projection(): void
    {
        [$row, $asset, , , , $payload] = $this->fixture();
        $officer = $this->actor(self::CONVERT);
        $wo = new MaintenanceWorkOrder();
        $wo->forceFill([
            'request_id' => $row->id, 'asset_id' => $asset->id, 'company_id' => $asset->company_id,
            'work_order_no' => 'TEST-'.Str::uuid(), 'work_type' => 'corrective', 'status' => 'draft',
            'scope_description' => 'Orphan fixture', 'created_by' => $officer->id, 'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ])->save();
        Sanctum::actingAs($officer);
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->assertSame(1, $row->workOrders()->count());
    }

    public function test_failure_after_ledger_insert_rolls_back_both_rows(): void
    {
        [$row, , , , , $payload] = $this->fixture();
        $officer = $this->actor(self::CONVERT);
        $dispatcher = MaintenanceRequestTransition::getEventDispatcher();
        MaintenanceRequestTransition::setEventDispatcher(clone $dispatcher);
        MaintenanceRequestTransition::created(static function (): void {
            throw new RuntimeException('Synthetic conversion failure');
        });
        try {
            try {
                app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $payload, $officer);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic conversion failure', $exception->getMessage());
            }
        } finally {
            MaintenanceRequestTransition::setEventDispatcher($dispatcher);
        }
        $this->assertSame(0, $row->workOrders()->count());
        $this->assertSame(2, $row->transitions()->count());
        Sanctum::actingAs($officer);
        $this->postJson($this->url($row), $payload)->assertCreated();
        $this->assertSame(1, $row->workOrders()->count());
        $this->assertSame(3, $row->transitions()->count());
    }
}
