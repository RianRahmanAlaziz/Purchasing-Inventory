<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class CreateLocalMaintenanceRequestTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 03:00:00', 'UTC'));
        // Existing asset permissions are seeded, not guaranteed by migrations.
        // Match MaintenanceAssetApiTest: register definitions within the
        // rollback fixture, without granting anything to existing roles.
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.assets.view',
            'maintenance.assets.view-all-companies',
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function asset(): MaintenanceAsset
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Request '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'REQ-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic office asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $actor->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();

        return $asset->refresh();
    }


    private const CREATE = 'maintenance.requests.create';
    private const GLOBAL = ['maintenance.requests.create-all-companies', 'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions = [self::CREATE], bool $role = true, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        if ($role) {
            $user->assignRole(Role::findOrCreate('req_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        }
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function data(array $changes = []): array
    {
        return array_replace([
            'description' => 'Synthetic repair report.',
            'reported_asset_text' => 'Unidentified synthetic asset.',
            'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function create(User $actor, array $data): array
    {
        return app(CreateLocalMaintenanceRequest::class)->create($data, $actor);
    }

    private function forbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected authorization rejection.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function invalid(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function conflict(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected request conflict.');
        } catch (MaintenanceRequestConflict $exception) {
            $this->assertSame('Identitas pengajuan sudah digunakan atau tidak konsisten.', $exception->getMessage());
        }
    }

    public function test_permission_registration_does_not_grant_roles(): void
    {
        foreach ([self::CREATE, self::GLOBAL[0]] as $name) {
            $this->assertTrue(Permission::query()->where('name', $name)->where('guard_name', 'web')->exists());
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090003_register_maintenance_request_intake_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_own_text_report_uses_authenticated_identity_and_server_time(): void
    {
        $actor = $this->actor();
        $before = MaintenanceAsset::query()->count();
        $result = $this->create($actor, $this->data(['description' => '  Synthetic repair report.  ']));
        $row = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame($actor->id, $row->requester_id);
        $this->assertSame($actor->id, $row->recorded_by);
        $this->assertSame('local', $row->source_system);
        $this->assertNull($row->reported_asset_id);
        $this->assertNull($row->reported_company_id);
        $this->assertNull($row->external_ref);
        $this->assertSame('Synthetic repair report.', $row->description);
        $this->assertSame('2026-12-14 03:00:00', $row->created_at->toDateTimeString());
        $this->assertSame($row->created_at->toDateTimeString(), $row->reported_at->toDateTimeString());
        $this->assertStringStartsWith('MR-', $row->request_no);
        $this->assertSame('requested', app(ResolveMaintenanceRequestState::class)->resolve($row, CarbonImmutable::now('UTC'))['status']);
        $this->assertSame($before, MaintenanceAsset::query()->count());
        $this->assertDatabaseCount('maintenance_request_transitions', 0);
    }

    public function test_missing_permission_inactive_account_and_roleless_nonemployee_are_forbidden(): void
    {
        foreach ([$this->actor([]), $this->actor(active: false), $this->actor(role: false)] as $actor) {
            $this->forbidden(fn () => $this->create($actor, $this->data()));
        }
        $this->assertDatabaseCount('maintenance_requests', 0);
    }

    public function test_identified_asset_requires_explicit_global_intake_and_asset_read_permissions(): void
    {
        $asset = $this->asset();
        $data = $this->data(['asset_id' => $asset->id]);
        foreach ([[], [self::GLOBAL[0]], array_slice(self::GLOBAL, 1), [self::GLOBAL[0], self::GLOBAL[1]]] as $extra) {
            $actor = $this->actor(array_merge([self::CREATE], $extra));
            $this->forbidden(fn () => $this->create($actor, $data));
        }
        $this->assertDatabaseCount('maintenance_requests', 0);
    }

    public function test_identified_asset_owner_is_derived_from_master_and_not_payload(): void
    {
        $asset = $this->asset();
        $actor = $this->actor(array_merge([self::CREATE], self::GLOBAL));
        $data = $this->data(['asset_id' => $asset->id, 'reported_asset_text' => null]);
        $row = $this->create($actor, $data)['row'];
        $this->assertSame($asset->id, $row->reported_asset_id);
        $this->assertSame($asset->company_id, $row->reported_company_id);
        $this->assertNull($row->reported_asset_text);
        $this->assertSame($asset->id, $row->reportedAsset->id);
        $this->assertNull(app(ResolveMaintenanceRequestState::class)->resolve($row, CarbonImmutable::now('UTC'))['reviewed_asset_id']);
    }

    public function test_invalid_or_inactive_asset_rejected_and_no_master_created(): void
    {
        $actor = $this->actor(array_merge([self::CREATE], self::GLOBAL));
        $asset = $this->asset();
        $asset->forceFill(['is_active' => false])->save();
        $this->invalid(fn () => $this->create($actor, $this->data(['asset_id' => $asset->id])), 'asset_id');
        $this->invalid(fn () => $this->create($actor, $this->data(['asset_id' => 999999999])), 'asset_id');
        $this->assertDatabaseCount('maintenance_requests', 0);
    }

    public function test_strict_input_blocks_spoofing_status_source_and_owner(): void
    {
        $actor = $this->actor();
        foreach ([
            'requester_id' => $actor->id, 'recorded_by' => $actor->id, 'reported_company_id' => 1,
            'company_id' => 1, 'source_system' => 'smart_salary', 'external_ref' => 'SS-1',
            'external_namespace' => 'external', 'request_no' => 'MR-1', 'status' => 'approved',
            'reported_at' => '2020-01-01', 'created_at' => '2020-01-01', 'fingerprint' => 'fake',
        ] as $field => $value) {
            $this->invalid(fn () => $this->create($actor, $this->data([$field => $value])), $field);
        }
        $this->assertDatabaseCount('maintenance_requests', 0);
    }

    public function test_missing_description_asset_hint_and_invalid_key_or_id_are_rejected(): void
    {
        $actor = $this->actor();
        foreach ([
            ['description', ['description' => '   ']],
            ['description', ['description' => str_repeat('x', 5001)]],
            ['reported_asset_text', ['reported_asset_text' => '  ']],
            ['idempotency_key', ['idempotency_key' => 'not-a-uuid']],
            ['asset_id', ['asset_id' => '1']],
            ['asset_id', ['asset_id' => 0]],
        ] as [$field, $changes]) {
            $this->invalid(fn () => $this->create($actor, $this->data($changes)), $field);
        }
        $this->assertDatabaseCount('maintenance_requests', 0);
    }

    public function test_identical_normalized_replay_returns_same_original_ticket(): void
    {
        $actor = $this->actor();
        $data = $this->data();
        $first = $this->create($actor, $data);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00', 'UTC'));
        $second = $this->create($actor, array_replace($data, [
            'idempotency_key' => strtoupper($data['idempotency_key']),
            'asset_id' => null, 'description' => '  '.$data['description'].' ',
        ]));
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['row']->id, $second['row']->id);
        $this->assertSame($first['row']->getAttributes(), $second['row']->getAttributes());
        $this->assertDatabaseCount('maintenance_requests', 1);
    }

    public function test_changed_payload_and_cross_actor_key_conflict_do_not_disclose_other_ticket(): void
    {
        $actor = $this->actor();
        $other = $this->actor();
        $data = $this->data();
        $first = $this->create($actor, $data)['row'];
        $this->conflict(fn () => $this->create($actor, array_replace($data, ['description' => 'Changed description'])));
        $this->conflict(fn () => $this->create($other, $data));
        $this->assertDatabaseCount('maintenance_requests', 1);
        $this->assertSame($data['description'], $first->fresh()->description);
    }

    public function test_replay_reauthorizes_current_permission_and_does_not_recertify_asset_activity(): void
    {
        $asset = $this->asset();
        $actor = $this->actor(array_merge([self::CREATE], self::GLOBAL));
        $data = $this->data(['asset_id' => $asset->id]);
        $first = $this->create($actor, $data)['row'];
        $asset->forceFill(['is_active' => false])->save();
        $this->assertTrue($this->create($actor, $data)['replayed']);
        $actor->revokePermissionTo(self::GLOBAL[0]);
        $this->forbidden(fn () => $this->create($actor, $data));
        $actor->givePermissionTo(self::GLOBAL[0]);
        $actor->forceFill(['is_active' => false])->save();
        $this->forbidden(fn () => $this->create($actor, $data));
        $this->assertDatabaseCount('maintenance_requests', 1);
        $this->assertSame($first->id, MaintenanceRequest::query()->sole()->id);
    }

    public function test_write_failure_rolls_back_and_retry_can_create_one_ticket(): void
    {
        $actor = $this->actor();
        $data = $this->data();
        $dispatcher = MaintenanceRequest::getEventDispatcher();
        MaintenanceRequest::setEventDispatcher(clone $dispatcher);
        MaintenanceRequest::created(static function (): void {
            throw new RuntimeException('Synthetic intake failure.');
        });
        try {
            try {
                $this->create($actor, $data);
                $this->fail('Expected synthetic write failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic intake failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceRequest::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('maintenance_requests', 0);
        $this->assertFalse($this->create($actor, $data)['replayed']);
        $this->assertDatabaseCount('maintenance_requests', 1);
    }
}
