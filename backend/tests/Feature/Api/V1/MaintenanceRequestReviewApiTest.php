<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceRequestReviewApiTest extends TestCase
{
    use DatabaseTransactions;

    private const REVIEW = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.requests.review', 'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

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

    private bool $reviewFixtureReady = false;

    private function actor(array $permissions): User
    {
        // Each test runs in its own rollback transaction. The migration
        // exercised by the registration test cannot provision later tests.
        // Apply the real migration inside the API fixture once per test;
        // the separate migration test still runs independently of this helper.
        if (! $this->reviewFixtureReady) {
            $migration = require database_path('migrations/2026_12_14_090005_register_maintenance_request_review_permission.php');
            $migration->up();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->reviewFixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('req_review_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(?User $owner = null): array
    {
        $owner ??= $this->actor(['maintenance.requests.create']);
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'reported_asset_text' => 'Synthetic asset',
            'description' => 'Synthetic report',
            'idempotency_key' => (string) Str::uuid(),
        ], $owner)['row'];
        $company = Company::query()->create(['name' => 'PT Review '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'REV-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        return [$row, $asset, ['asset_id' => (int) $asset->id,
            'reason' => 'Asset verified by officer', 'idempotency_key' => (string) Str::uuid()]];
    }

    private function url($row): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/review';
    }

    public function test_review_permission_is_registered_without_granting_roles(): void
    {
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_14_090005_register_maintenance_request_review_permission.php');
        $migration->up();
        $this->assertDatabaseHas('permissions', ['name' => 'maintenance.requests.review', 'guard_name' => 'web']);
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_authorized_review_appends_snapshot_and_replay(): void
    {
        [$row, $asset, $payload] = $this->fixture();
        $reviewer = $this->actor(self::REVIEW);
        Sanctum::actingAs($reviewer);
        $before = $row->getAttributes();
        $first = $this->postJson($this->url($row), $payload)->assertOk()
            ->assertJsonPath('data.to_status', 'reviewed')->assertJsonPath('meta.replayed', false);
        $second = $this->postJson($this->url($row), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(1, $row->transitions()->count());
        $this->assertDatabaseHas('maintenance_request_transitions', [
            'request_id' => $row->id, 'sequence_no' => 1, 'actor_id' => $reviewer->id,
            'reviewed_asset_id' => $asset->id, 'reviewed_company_id' => $asset->company_id,
        ]);
        $this->getJson('/api/v1/maintenance/requests/'.$row->id)->assertOk()->assertJsonPath('data.status', 'reviewed');
    }

    public function test_guest_and_incomplete_permissions_are_denied(): void
    {
        [$row, , $payload] = $this->fixture();
        $this->postJson($this->url($row), $payload)->assertUnauthorized();
        foreach (self::REVIEW as $missing) {
            Sanctum::actingAs($this->actor(array_values(array_diff(self::REVIEW, [$missing]))));
            $this->postJson($this->url($row), $payload)->assertForbidden();
        }
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_self_review_is_denied(): void
    {
        $owner = $this->actor([...self::REVIEW, 'maintenance.requests.create']);
        [$row, , $payload] = $this->fixture($owner);
        Sanctum::actingAs($owner);
        $this->postJson($this->url($row), $payload)->assertForbidden();
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_invalid_payload_and_inactive_asset_are_denied(): void
    {
        [$row, $asset, $payload] = $this->fixture();
        Sanctum::actingAs($this->actor(self::REVIEW));
        $this->postJson($this->url($row), $payload + ['reviewed_company_id' => 1])->assertUnprocessable();
        $this->postJson($this->url($row), array_replace($payload, ['reason' => ' ']))->assertUnprocessable();
        $asset->forceFill(['is_active' => false])->save();
        $this->postJson($this->url($row), $payload)->assertUnprocessable();
        $this->assertSame(0, $row->transitions()->count());
    }

    public function test_conflicting_replay_and_second_review_are_denied(): void
    {
        [$row, , $payload] = $this->fixture();
        Sanctum::actingAs($this->actor(self::REVIEW));
        $this->postJson($this->url($row), $payload)->assertOk();
        $this->postJson($this->url($row), array_replace($payload, ['reason' => 'Changed reason']))->assertConflict();
        $this->postJson($this->url($row), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        Sanctum::actingAs($this->actor(self::REVIEW));
        $this->postJson($this->url($row), $payload)->assertConflict();
        $this->assertSame(1, $row->transitions()->count());
    }
}
