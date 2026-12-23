<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceRequestReadApiTest extends TestCase
{
    use DatabaseTransactions;

    private const ENDPOINT =
    '/api/v1/maintenance/requests';

    private const CREATE =
    'maintenance.requests.create';

    private const VIEW =
    'maintenance.requests.view';

    private const GLOBAL =
    'maintenance.requests.view-all-companies';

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
        array $permissions = [],
        bool $active = true,
        bool $withRole = true,
    ): User {
        $user = User::factory()->create([
            'is_active' => $active,
        ]);

        if ($withRole) {
            $user->assignRole(
                Role::findOrCreate(
                    'req_read_' . Str::lower(Str::random(12)),
                    'web'
                )
            );
        $this->maintenanceAllCompaniesFixture($user);
        }

        foreach ($permissions as $permission) {
            $user->givePermissionTo(
                Permission::findByName(
                    $permission,
                    'web'
                )
            );
        }

        return $user;
    }

    private function ticket(
        User $actor,
        string $description = 'Synthetic maintenance report.',
    ): MaintenanceRequest {
        return app(
            CreateLocalMaintenanceRequest::class
        )->create([
            'reported_asset_text' => 'Synthetic asset',
            'description' => $description,
            'idempotency_key' => (string) Str::uuid(),
        ], $actor)['row'];
    }

    public function test_registration_does_not_grant_roles(): void
    {
        $before = DB::table('role_has_permissions')
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get()
            ->toArray();

        $migration = require database_path(
            'migrations/2026_12_14_064818_register_maintenance_request_read_permissions.php'
        );

        $migration->up();

        foreach ([self::VIEW, self::GLOBAL] as $name) {
            $this->assertDatabaseHas('permissions', [
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $this->assertEquals(
            $before,
            DB::table('role_has_permissions')
                ->orderBy('role_id')
                ->orderBy('permission_id')
                ->get()
                ->toArray()
        );
    }

    public function test_guest_cannot_read(): void
    {
        $this->getJson(self::ENDPOINT)
            ->assertUnauthorized();

        $this->getJson(self::ENDPOINT . '/1')
            ->assertUnauthorized();
    }

    public function test_create_permission_does_not_grant_read(): void
    {
        $actor = $this->actor([self::CREATE]);
        $ticket = $this->ticket($actor);

        Sanctum::actingAs($actor);

        $this->getJson(self::ENDPOINT)
            ->assertForbidden();

        $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertForbidden();
    }

    public function test_global_permission_alone_is_forbidden(): void
    {
        Sanctum::actingAs(
            $this->actor([self::GLOBAL])
        );

        $this->getJson(self::ENDPOINT)
            ->assertForbidden();
    }

    public function test_inactive_account_is_forbidden(): void
    {
        Sanctum::actingAs(
            $this->actor(
                [self::VIEW],
                active: false
            )
        );

        $this->getJson(self::ENDPOINT)
            ->assertForbidden();

        $this->getJson(self::ENDPOINT . '/1')
            ->assertForbidden();
    }

    public function test_roleless_nonemployee_is_forbidden(): void
    {
        Sanctum::actingAs(
            $this->actor(
                [self::VIEW],
                withRole: false
            )
        );

        $this->getJson(self::ENDPOINT)
            ->assertForbidden();
    }

    public function test_owner_only_sees_own_requests(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $other = $this->actor([
            self::CREATE,
        ]);

        $ownTicket = $this->ticket(
            $owner,
            'Own request'
        );

        $otherTicket = $this->ticket(
            $other,
            'Other private request'
        );

        Sanctum::actingAs($owner);

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $ownTicket->id
            )
            ->assertJsonPath(
                'meta.pagination.total',
                1
            )
            ->assertJsonMissing([
                'request_no' => $otherTicket->request_no,
            ]);
    }

    public function test_owner_can_read_detail(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $ticket = $this->ticket($owner);

        Sanctum::actingAs($owner);

        $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertOk()
            ->assertJsonPath('data.id', $ticket->id)
            ->assertJsonPath(
                'data.status',
                'requested'
            )
            ->assertJsonPath(
                'data.sequence_no',
                0
            )
            ->assertJsonPath(
                'data.description',
                $ticket->description
            );
    }

    public function test_other_request_returns_not_found(): void
    {
        $owner = $this->actor([
            self::CREATE,
        ]);

        $reader = $this->actor([
            self::VIEW,
        ]);

        $ticket = $this->ticket($owner);

        Sanctum::actingAs($reader);

        $hidden = $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertNotFound();

        $missing = $this->getJson(
            self::ENDPOINT . '/999999999'
        )->assertNotFound();

        $this->assertSame(
            $missing->json(),
            $hidden->json()
        );
    }

    public function test_global_reader_can_access_other_requests(): void
    {
        $first = $this->ticket(
            $this->actor([self::CREATE])
        );

        $second = $this->ticket(
            $this->actor([self::CREATE])
        );

        Sanctum::actingAs(
            $this->actor([
                self::VIEW,
                self::GLOBAL,
            ])
        );

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonFragment([
                'request_no' => $first->request_no,
            ])
            ->assertJsonFragment([
                'request_no' => $second->request_no,
            ]);

        $this->getJson(
            self::ENDPOINT . '/' . $first->id
        )->assertOk();

        $this->getJson(
            self::ENDPOINT . '/' . $second->id
        )->assertOk();
    }

    public function test_pagination_uses_visible_scope(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $first = $this->ticket($owner);
        $second = $this->ticket($owner);

        $this->ticket(
            $this->actor([self::CREATE])
        );

        Sanctum::actingAs($owner);

        $this->getJson(
            self::ENDPOINT . '?per_page=1&page=1'
        )->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $second->id
            )
            ->assertJsonPath(
                'meta.pagination.total',
                2
            );

        $this->getJson(
            self::ENDPOINT . '?per_page=1&page=2'
        )->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $first->id
            );
    }

    public function test_request_number_filter_cannot_escape_scope(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $own = $this->ticket($owner);

        $other = $this->ticket(
            $this->actor([self::CREATE])
        );

        Sanctum::actingAs($owner);

        $this->getJson(
            self::ENDPOINT . '?' . http_build_query([
                'request_no' => $own->request_no,
            ])
        )->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson(
            self::ENDPOINT . '?' . http_build_query([
                'request_no' => $other->request_no,
            ])
        )->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath(
                'meta.pagination.total',
                0
            );
    }

    public function test_invalid_filters_are_rejected(): void
    {
        Sanctum::actingAs(
            $this->actor([self::VIEW])
        );

        foreach (
            [
                ['requester_id' => 1],
                ['company_id' => 1],
                ['status' => 'approved'],
                ['per_page' => 101],
                ['page' => 0],
            ] as $filter
        ) {
            $this->getJson(
                self::ENDPOINT . '?' . http_build_query($filter)
            )->assertUnprocessable()
                ->assertJsonValidationErrors(
                    array_key_first($filter)
                );
        }
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $ticket = $this->ticket($owner);

        Sanctum::actingAs($owner);

        $detail = $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertOk();

        $list = $this->getJson(
            self::ENDPOINT
        )->assertOk();

        foreach (
            [
                'idempotency_key',
                'fingerprint',
                'external_ref',
                'external_namespace',
                'reported_requester',
                'reported_asset_id',
                'reported_company_id',
                'reviewed_asset_id',
                'reviewed_company_id',
                'reviewed_by',
            ] as $field
        ) {
            $detail->assertJsonMissingPath(
                'data.' . $field
            );

            $list->assertJsonMissingPath(
                'data.0.' . $field
            );
        }

        $this->assertStringContainsString(
            'no-store',
            $detail->headers->get('Cache-Control')
        );
    }

    public function test_permission_revocation_prevents_read(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $ticket = $this->ticket($owner);

        Sanctum::actingAs($owner);

        $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertOk();

        $owner->revokePermissionTo(self::VIEW);

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();

        $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertForbidden();
    }

    public function test_read_does_not_modify_request_or_ledger(): void
    {
        $owner = $this->actor([
            self::CREATE,
            self::VIEW,
        ]);

        $ticket = $this->ticket($owner);
        $before = $ticket->getAttributes();

        $transitionsBefore = DB::table(
            'maintenance_request_transitions'
        )->count();

        Sanctum::actingAs($owner);

        $this->getJson(self::ENDPOINT)
            ->assertOk();

        $this->getJson(
            self::ENDPOINT . '/' . $ticket->id
        )->assertOk();

        $this->assertSame(
            $before,
            $ticket->fresh()->getAttributes()
        );

        $this->assertSame(
            $transitionsBefore,
            DB::table(
                'maintenance_request_transitions'
            )->count()
        );
    }
}
