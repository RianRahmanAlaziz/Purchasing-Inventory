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
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvidence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceWorkOrderEvidenceApiTest extends TestCase
{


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

    private const REQUEST_AUDIT = [...self::SCOPE, 'maintenance.requests.view-history'];
    private const WO_AUDIT = [...self::READ, 'maintenance.work-orders.view-history'];

    private const ASSIGNED_READ = ['maintenance.work-orders.be-assigned',
        'maintenance.work-orders.execute-all-companies', 'maintenance.work-orders.view-assigned'];
    private const MINE = '/api/v1/maintenance/my-work-orders';

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private array $users = [];
    private array $roles = [];
    private array $requests = [];
    private array $assets = [];
    private array $companies = [];
    private array $permissionsBefore = [];

    private bool $fixtureReady = false;
    private bool $cleanupAllowed = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        Storage::fake('maintenance_private');
        $this->permissionsBefore = Permission::query()->pluck('id')->all();
        $this->cleanupAllowed = true;
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        try {
            if (! $this->cleanupAllowed) {
                return;
            }
            DB::transaction(function (): void {
                $orders = DB::table('maintenance_work_orders')->whereIn('request_id', $this->requests)->pluck('id');
                DB::table('maintenance_work_order_evidence')->whereIn('work_order_id', $orders)->delete();
                DB::table('maintenance_request_transitions')->whereIn('request_id', $this->requests)->delete();
                DB::table('maintenance_work_order_events')->whereIn('work_order_id', $orders)->delete();
                DB::table('maintenance_work_orders')->whereIn('id', $orders)->delete();
                DB::table('maintenance_requests')->whereIn('id', $this->requests)->delete();
                DB::table('maintenance_assets')->whereIn('id', $this->assets)->delete();
                DB::table('companies')->whereIn('id', $this->companies)->delete();
                foreach ($this->users as $id) {
                    $user = User::query()->findOrFail($id);
                    $user->syncRoles([]);
                    $user->syncPermissions([]);
                    $this->forgetMaintenanceScopeFixture((int) $id);
                    DB::table('users')->where('id', $id)->delete();
                }
                foreach ($this->roles as $id) {
                    Role::query()->findOrFail($id)->delete();
                }
                foreach (Permission::query()->whereNotIn('id', $this->permissionsBefore)->get() as $permission) {
                    $permission->delete();
                }
            });
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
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
                '2026_12_14_090022_register_maintenance_activity_history_permissions.php',
                '2026_12_15_090023_register_maintenance_assigned_work_order_read_permission.php',
                '2026_12_15_090025_register_maintenance_work_order_evidence_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $this->users[] = $user->id;
        $role = Role::findOrCreate('wo_evidence_'.Str::lower(Str::random(12)), 'web');
        $this->roles[] = $role->id;
        $user->assignRole($role);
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
        $this->requests[] = $row->id;
        $company = Company::query()->create(['name' => 'PT Decision '.Str::random(12)]);
        $this->companies[] = $company->id;
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'DEC-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        $this->assets[] = $asset->id;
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
        return $this->actor([...self::EXECUTE, 'maintenance.work-orders.view-assigned', 'maintenance.work-orders.evidence.upload', 'maintenance.work-orders.evidence.view']);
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

    private function filePayload(int $sequence = 2, ?string $key = null, string $bytes = self::PDF, string $name = 'private.pdf'): array
    {
        return [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
            'expected_sequence_no' => (string) $sequence,
            'idempotency_key' => $key ?? (string) Str::uuid(),
        ];
    }

    private function evidenceUrl(MaintenanceWorkOrder $wo): string
    {
        return $this->endpoint($wo, 'evidence');
    }

    private function working(): array
    {
        [$wo, $row, $asset, $pic, $dispatcher] = $this->assigned();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        return [$wo, $row, $asset, $pic, $dispatcher];
    }

    public function test_upload_replay_download_and_private_metadata(): void
    {
        [$wo, $row, $asset, $pic] = $this->working();
        $before = [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes()];
        Sanctum::actingAs($pic);
        $key = (string) Str::uuid();
        $url = $this->evidenceUrl($wo);
        $response = $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('meta.replayed', false)->assertJsonPath('data.sequence_no', 2)
            ->assertJsonPath('data.uploaded_by', (int) $pic->id)->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonMissingPath('data.storage_key')->assertJsonMissingPath('data.sha256')
            ->assertJsonMissingPath('data.idempotency_key');
        $id = $response->json('data.id');
        $file = MaintenanceWorkOrderEvidence::query()->findOrFail($id);
        Storage::disk('maintenance_private')->assertExists($file->storage_key);
        $this->assertSame(self::PDF, Storage::disk('maintenance_private')->get($file->storage_key));
        $this->assertSame($response->json('data'), $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $download = $this->get($url.'/'.$id.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::PDF, $download->getContent());
        $this->assertStringContainsString('attachment;', $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertSame($before, [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes()]);
        $this->assertCount(1, Storage::disk('maintenance_private')->allFiles());
    }

    public function test_guest_and_missing_permissions_are_denied(): void
    {
        [$wo] = $this->working();
        $url = $this->evidenceUrl($wo);
        $this->getJson($url)->assertUnauthorized();
        $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertUnauthorized();
        Sanctum::actingAs($this->actor(self::ASSIGNED_READ));
        $this->getJson($url)->assertForbidden();
        $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertForbidden();
        Sanctum::actingAs($this->actor(self::READ));
        $this->getJson($url)->assertForbidden();
    }

    public function test_other_pic_and_wrong_parent_cannot_access_files(): void
    {
        [$wo, , , $pic] = $this->working();
        [$other, , , $otherPic] = $this->working();
        $url = $this->evidenceUrl($wo);
        Sanctum::actingAs($pic);
        $id = $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        Sanctum::actingAs($otherPic);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/'.$id.'/download')->assertNotFound();
        $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson($this->evidenceUrl($other).'/'.$id.'/download')->assertNotFound();
        Sanctum::actingAs($this->actor([...self::READ, 'maintenance.work-orders.evidence.view']));
        $this->getJson($this->evidenceUrl($other).'/'.$id.'/download')->assertNotFound();
        $this->get($url.'/'.$id.'/download')->assertOk();
    }

    public function test_upload_rejects_wrong_state_stale_sequence_and_spoofing(): void
    {
        [$wo, , , $pic] = $this->assigned();
        Sanctum::actingAs($pic);
        $url = $this->evidenceUrl($wo);
        $this->post($url, $this->filePayload(1), ['Accept' => 'application/json'])->assertConflict();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        $this->post($url, $this->filePayload(1), ['Accept' => 'application/json'])->assertConflict();
        foreach (['storage_key', 'uploaded_by', 'sha256', 'status', 'work_order_id'] as $field) {
            $this->post($url, $this->filePayload() + [$field => 'fake'], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->post($url.'?page=1', $this->filePayload(), ['Accept' => 'application/json'])->assertUnprocessable();
        $this->getJson($url.'?page=1')->assertUnprocessable();
        $this->assertSame([], Storage::disk('maintenance_private')->allFiles());
    }

    public function test_invalid_file_and_changed_replay_are_rejected(): void
    {
        [$wo, , , $pic] = $this->working();
        Sanctum::actingAs($pic);
        $url = $this->evidenceUrl($wo);
        $this->post($url, $this->filePayload(bytes: '<?php echo 1;'), ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($url, $this->filePayload(name: 'fake.exe'), ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($url, $this->filePayload(bytes: str_repeat('a', 10 * 1024 * 1024 + 1)), ['Accept' => 'application/json'])->assertUnprocessable();
        $key = (string) Str::uuid();
        $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertCreated();
        $this->post($url, $this->filePayload(key: $key, bytes: str_replace('Catalog', 'Pages', self::PDF)), ['Accept' => 'application/json'])->assertConflict();
        $this->assertCount(1, Storage::disk('maintenance_private')->allFiles());
    }

    public function test_closed_work_order_retains_files_for_authorized_global_reader(): void
    {
        [$wo, , , $pic] = $this->working();
        $url = $this->evidenceUrl($wo);
        Sanctum::actingAs($pic);
        $key = (string) Str::uuid();
        $id = $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        $this->post($url, $this->filePayload(3), ['Accept' => 'application/json'])->assertCreated();
        $verifier = $this->actor([...self::VERIFY, 'maintenance.work-orders.evidence.view']);
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $this->verification(), $verifier);
        $this->getJson($url)->assertNotFound();
        $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertNotFound();
        Sanctum::actingAs($verifier);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->get($url.'/'.$id.'/download')->assertOk();
        $this->post($url, $this->filePayload(4), ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_rework_keeps_previous_evidence_and_binds_new_sequence(): void
    {
        [$wo, , , $pic] = $this->working();
        $url = $this->evidenceUrl($wo);
        Sanctum::actingAs($pic);
        $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertCreated();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'return_for_rework', $this->verification(), $this->actor(self::VERIFY));
        $this->post($url, $this->filePayload(4), ['Accept' => 'application/json'])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.sequence_no', 2)
            ->assertJsonPath('data.1.sequence_no', 4);
    }

    public function test_missing_or_corrupted_bytes_and_revocation_fail_closed(): void
    {
        [$wo, , , $pic] = $this->working();
        Sanctum::actingAs($pic);
        $url = $this->evidenceUrl($wo);
        $key = (string) Str::uuid();
        $id = $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $file = MaintenanceWorkOrderEvidence::query()->findOrFail($id);
        Storage::disk('maintenance_private')->put($file->storage_key, 'corrupt');
        $this->getJson($url.'/'.$id.'/download')->assertConflict();
        $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertConflict();
        Storage::disk('maintenance_private')->delete($file->storage_key);
        $this->getJson($url.'/'.$id.'/download')->assertNotFound();
        $pic->revokePermissionTo('maintenance.work-orders.evidence.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson($url)->assertForbidden();
    }

    public function test_upload_metadata_failure_rolls_back_and_cleans_private_bytes(): void
    {
        [$wo, , , $pic] = $this->working();
        Sanctum::actingAs($pic);
        $url = $this->evidenceUrl($wo);
        $key = (string) Str::uuid();
        $dispatcher = MaintenanceWorkOrderEvidence::getEventDispatcher();
        MaintenanceWorkOrderEvidence::setEventDispatcher(clone $dispatcher);
        MaintenanceWorkOrderEvidence::created(static function (): void {
            throw new RuntimeException('Synthetic evidence failure');
        });
        try {
            $this->withoutExceptionHandling();
            try {
                $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json']);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Synthetic evidence failure', $exception->getMessage());
            }
        } finally {
            MaintenanceWorkOrderEvidence::setEventDispatcher($dispatcher);
            $this->withExceptionHandling();
        }
        $this->assertSame(0, MaintenanceWorkOrderEvidence::query()->where('work_order_id', $wo->id)->count());
        $this->assertSame([], Storage::disk('maintenance_private')->allFiles());
        $this->post($url, $this->filePayload(key: $key), ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_permission_migration_registers_without_grants_and_count_limit(): void
    {
        [$wo, , , $pic] = $this->working();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_15_090025_register_maintenance_work_order_evidence_permissions.php');
        $migration->up();
        foreach (['maintenance.work-orders.evidence.upload', 'maintenance.work-orders.evidence.view'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        Sanctum::actingAs($pic);
        $url = $this->evidenceUrl($wo);
        for ($i = 0; $i < 20; $i++) {
            $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertCreated();
        }
        $this->post($url, $this->filePayload(), ['Accept' => 'application/json'])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonCount(20, 'data');
        $this->assertCount(20, Storage::disk('maintenance_private')->allFiles());
    }
}
