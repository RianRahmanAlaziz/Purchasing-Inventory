<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Queries\BuildMaintenanceGaAuditReport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceFacilityCheckApiTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/v1/maintenance/facility-checks';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());

        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );

        app(ModulePermissionRegistrar::class)->register([
            'maintenance.facility-checks.view',
            'maintenance.facility-checks.view-assigned',
            'maintenance.facility-checks.schedule',
            'maintenance.facility-checks.inspect',
            'maintenance.facility-checks.cancel',
            'maintenance.facility-checks.followup',
            'maintenance.company-scopes.manage',
            'maintenance.requests.create',
            'maintenance.requests.create-all-companies',
            'maintenance.assets.view',
            'maintenance.assets.view-all-companies',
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
            'name' => 'facility-'.Str::uuid(),
            'guard_name' => 'web',
        ]));

        $user->givePermissionTo($permissions);

        return $user;
    }

    private function fixture(): array
    {
        $company = Company::query()->create([
            'name' => 'PT Facility '.Str::random(10),
        ]);

        $admin = $this->actor([
            'maintenance.company-scopes.manage',
        ]);

        $manager = $this->actor([
            'maintenance.facility-checks.view',
            'maintenance.facility-checks.schedule',
            'maintenance.facility-checks.cancel',
            'maintenance.facility-checks.followup',
            'maintenance.requests.create',
            'maintenance.requests.create-all-companies',
            'maintenance.assets.view',
            'maintenance.assets.view-all-companies',
        ]);

        $inspector = $this->actor([
            'maintenance.facility-checks.view-assigned',
            'maintenance.facility-checks.inspect',
        ]);

        foreach ([$manager, $inspector] as $actor) {
            app(ChangeMaintenanceCompanyScope::class)->execute(
                $actor->id,
                $company->id,
                true,
                'Verified facility test scope',
                (string) Str::uuid(),
                $admin
            );
        }

        $asset = new MaintenanceAsset;

        $asset->forceFill([
            'company_id' => $company->id,
            'sequence_number' => 1,
            'asset_code' => 'FC-'.Str::random(15),
            'asset_name' => 'Gedung pengujian',
            'asset_type' => 'building',
            'registration_source' => 'legacy_manual',
            'registered_by' => $manager->id,
            'registered_at' => now(),
            'is_active' => true,
        ])->save();

        return [$company, $manager, $inspector, $asset];
    }

    private function payload(array $fixture): array
    {
        [$company,, $inspector, $asset] = $fixture;

        return [
            'company_id' => $company->id,
            'asset_id' => $asset->id,
            'assigned_to' => $inspector->id,
            'check_type' => 'cleanliness',
            'location' => 'Lantai 1',
            'scheduled_on' => '2026-12-21',
            'checklist' => [
                'Kebersihan lantai',
                'Kondisi tempat sampah',
            ],
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_weekly_schedule_and_replay(): void
    {
        $fixture = $this->fixture();

        Sanctum::actingAs($fixture[1]);

        $payload = $this->payload($fixture);

        $id = $this->postJson(self::URL, $payload)
            ->assertCreated()
            ->assertJsonPath('data.period_start', '2026-12-21')
            ->assertJsonPath('data.period_end', '2026-12-27')
            ->json('data.id');

        $this->postJson(self::URL, $payload)
            ->assertOk()
            ->assertJsonPath('meta.replayed', true)
            ->assertJsonPath('data.id', $id);

        $payload['location'] = 'Lokasi berbeda';

        $this->postJson(self::URL, $payload)->assertStatus(409);
    }

    public function test_quarterly_building_schedule(): void
    {
        $fixture = $this->fixture();

        Sanctum::actingAs($fixture[1]);

        $payload = $this->payload($fixture);
        $payload['check_type'] = 'building_condition';
        $payload['scheduled_on'] = '2026-12-21';

        $this->postJson(self::URL, $payload)
            ->assertCreated()
            ->assertJsonPath('data.period_start', '2026-10-01')
            ->assertJsonPath('data.period_end', '2026-12-31');
    }

    public function test_cross_company_without_scope_is_forbidden(): void
    {
        $fixture = $this->fixture();

        $outsider = $this->actor([
            'maintenance.facility-checks.view',
            'maintenance.facility-checks.schedule',
        ]);

        Sanctum::actingAs($outsider);

        $this->postJson(self::URL, $this->payload($fixture))
            ->assertForbidden();

        $this->getJson(self::URL.'?company_id='.$fixture[0]->id)
            ->assertForbidden();
    }

    public function test_only_assigned_inspector_can_complete_checklist(): void
    {
        $fixture = $this->fixture();

        Sanctum::actingAs($fixture[1]);

        $id = $this->postJson(self::URL, $this->payload($fixture))
            ->assertCreated()
            ->json('data.id');

        $payload = [
            'results' => [
                ['item_no' => 1, 'outcome' => 'pass'],
                ['item_no' => 2, 'outcome' => 'fail', 'note' => 'Perlu diganti'],
            ],
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->postJson(self::URL.'/'.$id.'/complete', $payload)
            ->assertForbidden();

        Sanctum::actingAs($fixture[2]);

        $incomplete = $payload;
        array_pop($incomplete['results']);

        $this->postJson(self::URL.'/'.$id.'/complete', $incomplete)
            ->assertUnprocessable();

        $this->postJson(self::URL.'/'.$id.'/complete', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed');

        $this->postJson(self::URL.'/'.$id.'/complete', $payload)
            ->assertOk()
            ->assertJsonPath('meta.replayed', true);

        $this->assertDatabaseHas('maintenance_facility_check_events', [
            'check_id' => $id,
            'actor_id' => $fixture[2]->id,
            'event_type' => 'complete',
        ]);

        $payload['idempotency_key'] = (string) Str::uuid();

        $this->postJson(self::URL.'/'.$id.'/complete', $payload)
            ->assertStatus(409);
    }

    public function test_failed_finding_creates_one_maintenance_request(): void
    {
        $fixture = $this->fixture();

        Sanctum::actingAs($fixture[1]);

        $id = $this->postJson(self::URL, $this->payload($fixture))
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($fixture[2]);

        $this->postJson(self::URL.'/'.$id.'/complete', [
            'results' => [
                ['item_no' => 1, 'outcome' => 'pass'],
                ['item_no' => 2, 'outcome' => 'fail', 'note' => 'Kerusakan fasilitas'],
            ],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        Sanctum::actingAs($fixture[1]);

        $payload = [
            'item_no' => 2,
            'asset_id' => $fixture[3]->id,
            'idempotency_key' => (string) Str::uuid(),
        ];

        $requestId = $this->postJson(self::URL.'/'.$id.'/followup', $payload)
            ->assertCreated()
            ->json('data.request_id');

        $this->postJson(self::URL.'/'.$id.'/followup', $payload)
            ->assertOk()
            ->assertJsonPath('data.request_id', $requestId);

        $this->assertDatabaseHas('maintenance_facility_followups', [
            'check_id' => $id,
            'item_no' => 2,
            'request_id' => $requestId,
        ]);

        $payload['idempotency_key'] = (string) Str::uuid();

        $this->postJson(self::URL.'/'.$id.'/followup', $payload)
            ->assertStatus(409);
    }

    public function test_roleless_inspector_cannot_receive_assignment(): void
    {
        $fixture = $this->fixture();

        $fixture[2]->syncRoles([]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($fixture[1]);

        $payload = $this->payload($fixture);

        $this->postJson(self::URL, $payload)
            ->assertForbidden();

        $this->assertDatabaseMissing(
            'maintenance_facility_checks',
            ['idempotency_key' => $payload['idempotency_key']]
        );
    }

    public function test_audit_excludes_inconsistent_request_history(): void
    {
        $fixture = $this->fixture();

        $request = app(
            CreateLocalMaintenanceRequest::class
        )->create([
            'asset_id' => $fixture[3]->id,
            'description' => 'Synthetic audit request',
            'idempotency_key' => (string) Str::uuid(),
        ], $fixture[1])['row'];

        $eventId = DB::table('maintenance_request_transitions')
            ->insertGetId([
                'request_id' => $request->id,
                'sequence_no' => 1,
                'from_status' => 'requested',
                'to_status' => 'cancelled',
                'actor_id' => $fixture[1]->id,
                'reason' => 'Synthetic cancellation',
                'idempotency_key' => (string) Str::uuid(),
                'fingerprint' => hash('sha256', (string) Str::uuid()),
                'created_at' => $request->created_at,
            ]);

        $report = app(
            BuildMaintenanceGaAuditReport::class
        );

        $from = now('UTC')->subDay()->toDateTimeString();
        $to = now('UTC')->addDay()->toDateTimeString();

        $query = fn () => $report->query(
            $fixture[0]->id,
            [$fixture[0]->id],
            $from,
            $to,
            'request'
        );

        $this->assertSame(1, $query()->count());

        DB::table('maintenance_request_transitions')
            ->where('id', $eventId)
            ->update([
                'created_at' => $request->created_at->copy()->subSecond(),
            ]);

        $this->assertSame(0, $query()->count());
    }
}
