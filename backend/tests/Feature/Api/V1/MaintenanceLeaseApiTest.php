<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceLeaseApiTest extends TestCase
{
    private const URL = '/api/v1/maintenance/leases';

    private const PERMISSIONS = [
        'maintenance.leases.view',
        'maintenance.leases.create',
        'maintenance.leases.monitor',
        'maintenance.leases.files.upload',
        'maintenance.leases.files.download',
        'maintenance.company-scopes.manage',
    ];

    private array $companies = [];

    private array $users = [];

    private array $roles = [];

    private array $permissionsBefore = [];

    private bool $cleanupAllowed = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );
        $this->assertSame(0, DB::transactionLevel());

        Storage::fake('maintenance_private');

        $this->permissionsBefore = Permission::query()->pluck('id')->all();
        $this->cleanupAllowed = true;

        app(ModulePermissionRegistrar::class)->register(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->cleanupAllowed) {
                DB::transaction(function (): void {
                    $leases = DB::table('maintenance_leases')
                        ->whereIn('company_id', $this->companies)
                        ->pluck('id');

                    $terms = DB::table('maintenance_lease_terms')
                        ->whereIn('lease_id', $leases)->pluck('id');

                    DB::table('maintenance_lease_files')
                        ->whereIn('lease_id', $leases)->delete();

                    DB::table('maintenance_lease_monitor_events')
                        ->whereIn('term_id', $terms)->delete();

                    DB::table('maintenance_lease_terms')
                        ->whereIn('id', $terms)->delete();

                    DB::table('maintenance_leases')
                        ->whereIn('id', $leases)->delete();

                    DB::table('maintenance_user_company_scopes')
                        ->whereIn('company_id', $this->companies)->delete();

                    foreach ($this->users as $id) {
                        $user = User::query()->findOrFail($id);
                        $user->syncRoles([]);
                        $user->syncPermissions([]);
                        DB::table('users')->where('id', $id)->delete();
                    }

                    foreach ($this->roles as $id) {
                        Role::query()->findOrFail($id)->delete();
                    }

                    DB::table('companies')
                        ->whereIn('id', $this->companies)->delete();

                    Permission::query()
                        ->whereIn('name', self::PERMISSIONS)
                        ->whereNotIn('id', $this->permissionsBefore)
                        ->get()->each(fn ($permission) => $permission->delete());
                });
            }
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->users[] = $user->id;

        $role = Role::create([
            'name' => 'lease-'.Str::uuid(),
            'guard_name' => 'web',
        ]);

        $this->roles[] = $role->id;

        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function fixture(): array
    {
        $company = Company::query()->create([
            'name' => 'PT Lease '.Str::random(10),
        ]);

        $this->companies[] = $company->id;

        $admin = $this->actor(['maintenance.company-scopes.manage']);

        $manager = $this->actor(array_filter(
            self::PERMISSIONS,
            fn ($permission) => $permission !== 'maintenance.company-scopes.manage'
        ));

        app(ChangeMaintenanceCompanyScope::class)->execute(
            $manager->id,
            $company->id,
            true,
            'Verified lease fixture scope',
            (string) Str::uuid(),
            $admin
        );

        return [$company, $manager, $admin];
    }

    private function payload(Company $company): array
    {
        return [
            'company_id' => $company->id,
            'location' => 'Gedung Kantor Jakarta',
            'provider' => 'PT Property Test',
            'agreement_no' => 'AGREEMENT-001',
            'start_date' => '2026-01-01',
            'end_date' => '2027-12-31',
            'currency' => 'IDR',
            'terms' => [
                ['due_date' => '2026-12-25', 'amount' => '10000000.00'],
                ['due_date' => '2027-06-25', 'amount' => '10000000.00'],
            ],
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_create_multiple_terms_and_replay(): void
    {
        [$company, $manager] = $this->fixture();

        Sanctum::actingAs($manager);

        $payload = $this->payload($company);

        $id = $this->postJson(self::URL, $payload)
            ->assertCreated()
            ->assertJsonCount(2, 'data.terms')
            ->json('data.id');

        $this->postJson(self::URL, $payload)
            ->assertOk()
            ->assertJsonPath('meta.replayed', true)
            ->assertJsonPath('data.id', $id);

        $payload['provider'] = 'Changed provider';

        $this->postJson(self::URL, $payload)->assertStatus(409);
    }

    public function test_cross_company_access_is_forbidden(): void
    {
        [$company, $manager] = $this->fixture();

        Sanctum::actingAs($manager);

        $id = $this->postJson(self::URL, $this->payload($company))
            ->assertCreated()->json('data.id');

        $outsider = $this->actor([
            'maintenance.leases.view',
            'maintenance.leases.create',
        ]);

        Sanctum::actingAs($outsider);

        $this->getJson(self::URL.'/'.$id)->assertForbidden();

        $this->postJson(self::URL, $this->payload($company))
            ->assertForbidden();
    }

    public function test_monthly_due_and_monitor_history(): void
    {
        [$company, $manager] = $this->fixture();

        Sanctum::actingAs($manager);

        $lease = $this->postJson(self::URL, $this->payload($company))
            ->assertCreated()->json('data');

        $termId = $lease['terms'][0]['id'];

        $url = self::URL.'/'.$lease['id'].'/terms/'.$termId;

        $payload = [
            'event_type' => 'checked',
            'note' => 'Jatuh tempo kontrak telah diperiksa.',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->postJson($url.'/monitor', $payload)->assertCreated();

        $this->postJson($url.'/monitor', $payload)
            ->assertOk()->assertJsonPath('meta.replayed', true);

        $this->postJson($url.'/monitor', [
            'event_type' => 'reminder',
            'note' => 'Pengingat dikirim ke PIC terkait.',
            'recipient' => 'Finance PIC',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->getJson($url.'/history')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson(
            self::URL.'/due?company_id='.$company->id
                .'&from=2026-12-01&to=2026-12-31'
        )->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_private_contract_upload_replay_and_download(): void
    {
        [$company, $manager] = $this->fixture();

        Sanctum::actingAs($manager);

        $id = $this->postJson(self::URL, $this->payload($company))
            ->assertCreated()->json('data.id');

        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $key = (string) Str::uuid();

        $fileId = $this->post(self::URL.'/'.$id.'/files', [
            'file' => UploadedFile::fake()->createWithContent('contract.pdf', $pdf),
            'idempotency_key' => $key,
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonMissingPath('data.storage_key')
            ->json('data.id');

        $this->post(self::URL.'/'.$id.'/files', [
            'file' => UploadedFile::fake()->createWithContent('contract.pdf', $pdf),
            'idempotency_key' => $key,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('meta.replayed', true);

        $url = self::URL.'/'.$id.'/files/'.$fileId.'/download';

        $response = $this->get($url)->assertOk();
        $this->assertSame($pdf, $response->getContent());

        $outsider = $this->actor([
            'maintenance.leases.view',
            'maintenance.leases.files.download',
        ]);

        Sanctum::actingAs($outsider);

        $this->getJson($url)->assertForbidden();
    }
}
