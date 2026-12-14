<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceRequestIntakeApiTest extends TestCase
{
    use DatabaseTransactions;

    private const ENDPOINT =
    '/api/v1/maintenance/requests';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(
            'testing',
            app()->environment()
        );

        $this->assertSame(
            'mysql',
            DB::getDefaultConnection()
        );

        $this->assertSame(
            'purchasing_test',
            DB::selectOne(
                'SELECT DATABASE() AS name'
            )->name
        );

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();

        parent::tearDown();
    }

    private function actor(
        bool $authorized = true,
        bool $active = true,
    ): User {
        $user = User::factory()->create([
            'is_active' => $active,
        ]);

        $role = Role::findOrCreate(
            'request_api_' . Str::lower(Str::random(12)),
            'web'
        );

        $user->assignRole($role);

        if ($authorized) {
            $permission = Permission::findOrCreate(
                'maintenance.requests.create',
                'web'
            );

            $user->givePermissionTo($permission);
        }

        return $user;
    }

    private function payload(array $changes = []): array
    {
        return array_replace([
            'reported_asset_text' => 'AC ruang meeting',
            'description' => 'AC tidak dingin.',
            'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    public function test_guest_cannot_submit(): void
    {
        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertUnauthorized();
    }

    public function test_missing_permission_is_forbidden(): void
    {
        Sanctum::actingAs($this->actor(false));

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertForbidden();
    }

    public function test_inactive_account_is_forbidden(): void
    {
        Sanctum::actingAs(
            $this->actor(active: false)
        );

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertForbidden();
    }

    public function test_authorized_actor_can_submit(): void
    {
        $actor = $this->actor();

        Sanctum::actingAs($actor);

        $payload = $this->payload();

        $response = $this->postJson(
            self::ENDPOINT,
            $payload
        );

        $response
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.replayed', false)
            ->assertJsonPath('data.source_system', 'local')
            ->assertJsonMissingPath('data.fingerprint')
            ->assertJsonMissingPath('data.idempotency_key')
            ->assertJsonMissingPath('data.external_ref');

        $this->assertDatabaseHas(
            'maintenance_requests',
            [
                'id' => $response->json('data.id'),
                'requester_id' => $actor->id,
                'recorded_by' => $actor->id,
                'description' => $payload['description'],
            ]
        );
    }

    public function test_identical_replay_returns_original(): void
    {
        Sanctum::actingAs($this->actor());

        $payload = $this->payload();

        $first = $this->postJson(
            self::ENDPOINT,
            $payload
        )->assertCreated();

        $second = $this->postJson(
            self::ENDPOINT,
            $payload
        )->assertOk()
            ->assertJsonPath('meta.replayed', true);

        $this->assertSame(
            $first->json('data'),
            $second->json('data')
        );
    }

    public function test_changed_payload_returns_conflict(): void
    {
        Sanctum::actingAs($this->actor());

        $payload = $this->payload();

        $this->postJson(
            self::ENDPOINT,
            $payload
        )->assertCreated();

        $this->postJson(
            self::ENDPOINT,
            array_replace($payload, [
                'description' => 'Laporan diubah.',
            ])
        )->assertConflict();
    }

    public function test_unknown_fields_are_rejected(): void
    {
        Sanctum::actingAs($this->actor());

        foreach (
            [
                'requester_id' => 1,
                'company_id' => 1,
                'status' => 'approved',
                'source_system' => 'smart_salary',
                'external_ref' => 'SS-123',
            ] as $field => $value
        ) {
            $this->postJson(
                self::ENDPOINT,
                $this->payload([$field => $value])
            )->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_missing_description_is_rejected(): void
    {
        Sanctum::actingAs($this->actor());

        $this->postJson(
            self::ENDPOINT,
            $this->payload(['description' => ''])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('description');
    }

    public function test_string_asset_id_is_rejected(): void
    {
        Sanctum::actingAs($this->actor());

        $this->postJson(
            self::ENDPOINT,
            $this->payload(['asset_id' => '1'])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('asset_id');
    }

    public function test_linked_intake_requires_extra_permission(): void
    {
        Sanctum::actingAs($this->actor());

        $this->postJson(
            self::ENDPOINT,
            $this->payload(['asset_id' => 1])
        )->assertForbidden();
    }
}
