<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\AccessMaintenanceDocumentFile;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceDocumentFileEvent;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Committed, isolated fixture with fake private disk; serial purchasing_test only. */
final class AccessMaintenanceDocumentFileTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PERMISSIONS = [
        'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
        'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
        'maintenance.documents.view', 'maintenance.documents.files.upload',
        'maintenance.documents.files.download',
    ];
    private array $fixture = [];
    private array $tempFiles = [];
    private array $rolesBefore = [];
    private array $permissionsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        Storage::fake(MaintenanceDocumentFile::DISK);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();

        $this->fixture = DB::transaction(function (): array {
            $createdPermissions = [];
            foreach (self::PERMISSIONS as $name) {
                $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissions[] = (int) $permission->id;
                }
            }
            $role = Role::query()->create(['name' => 'doc_file_test_'.Str::lower(Str::random(16)), 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $users = [];
            for ($i = 0; $i < 3; $i++) {
                $user = User::factory()->create(['is_active' => true]);
                $user->assignRole($role);
        $this->maintenanceAllCompaniesFixture($user);
                $user->givePermissionTo(self::PERMISSIONS);
                $users[] = (int) $user->id;
            }
            $company = Company::query()->create(['name' => 'PT Document File '.Str::random(12)]);
            $asset = DB::table('maintenance_assets')->insertGetId([
                'company_id' => $company->id, 'sequence_number' => 1,
                'asset_code' => 'DOCFILE-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic document file vehicle',
                'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                'registered_by' => $users[0], 'registered_at' => '2026-12-10 07:00:00',
                'is_active' => true, 'created_at' => '2026-12-10 07:00:00', 'updated_at' => '2026-12-10 07:00:00',
            ]);
            $profile = DB::table('maintenance_vehicle_profiles')->insertGetId([
                'asset_id' => $asset, 'meter_mode' => 'odometer_km', 'created_by' => $users[0],
                'created_at' => '2026-12-10 07:00:00', 'updated_at' => '2026-12-10 07:00:00',
            ]);
            $req = DB::table('maintenance_document_requirements')->insertGetId([
                'vehicle_profile_id' => $profile, 'document_type' => 'kir',
                'created_by' => $users[0], 'created_at' => '2026-12-11 01:00:00',
            ]);
            $versions = [];
            for ($i = 0; $i < 2; $i++) {
                $versions[] = DB::table('maintenance_document_versions')->insertGetId([
                    'requirement_id' => $req, 'change_kind' => 'initial',
                    'owner_company_id' => $company->id, 'document_number' => 'SYNTHETIC-'.$i,
                    'valid_from' => '2026-12-11', 'expires_on' => '2027-06-11',
                    'evidence_reference' => 'Synthetic reference.', 'notes' => 'Synthetic candidate.',
                    'submitted_by' => $users[0], 'created_at' => '2026-12-11 02:00:00',
                ]);
            }
            return ['users' => $users, 'role' => (int) $role->id, 'company' => (int) $company->id,
                'asset' => $asset, 'profile' => $profile, 'requirement' => $req, 'versions' => $versions,
                'created_permissions' => $createdPermissions];
        });
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->tempFiles as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            if ($this->fixture !== []) {
                $f = $this->fixture;
                DB::transaction(function () use ($f): void {
                    $files = DB::table('maintenance_document_files')->whereIn('document_version_id', $f['versions'])->pluck('id');
                    DB::table('maintenance_document_file_events')->whereIn('file_id', $files)->delete();
                    DB::table('maintenance_document_files')->whereIn('id', $files)->delete();
                    DB::table('maintenance_document_decisions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_versions')->whereIn('id', $f['versions'])->delete();
                    DB::table('maintenance_document_requirements')->where('id', $f['requirement'])->delete();
                    DB::table('maintenance_vehicle_profiles')->where('id', $f['profile'])->delete();
                    DB::table('maintenance_assets')->where('id', $f['asset'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    foreach ($f['users'] as $id) {
                        $user = User::query()->findOrFail($id);
                        $user->syncRoles([]);
                        $user->syncPermissions([]);
                        $this->forgetMaintenanceScopeFixture((int) $id);
                        DB::table('users')->where('id', $id)->delete();
                    }
                    Role::query()->findOrFail($f['role'])->delete();
                    foreach ($f['created_permissions'] as $id) {
                        Permission::query()->findOrFail($id)->delete();
                    }
                });
                $this->assertSame($this->rolesBefore, Role::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame($this->permissionsBefore, Permission::query()->orderBy('id')->pluck('id')->all());
            }
        } finally {
            $this->travelBack();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function actor(int $index = 0): User
    {
        return User::query()->findOrFail($this->fixture['users'][$index]);
    }

    private function uploadFile(string $bytes = self::PDF, string $name = 'private.pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mga-file-action-');
        $this->assertNotFalse($path);
        $this->tempFiles[] = $path;
        $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));

        return new UploadedFile($path, $name, 'application/octet-stream', UPLOAD_ERR_OK, true);
    }

    private function upload(int $index = 0, ?User $actor = null, string $bytes = self::PDF): array
    {
        return app(AccessMaintenanceDocumentFile::class)->upload(
            $this->fixture['versions'][$index], $this->uploadFile($bytes), $actor ?? $this->actor()
        );
    }

    private function download(int $index = 0, ?User $actor = null): \Symfony\Component\HttpFoundation\Response
    {
        return app(AccessMaintenanceDocumentFile::class)->download($this->fixture['versions'][$index], $actor ?? $this->actor(1));
    }

    private function assertFileError(string $reason, int $status, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected domain file error.');
        } catch (MaintenanceDocumentFileException $exception) {
            $this->assertSame($reason, $exception->reasonCode);
            $this->assertSame($status, $exception->httpStatus);
        }
    }

    private function assertForbidden(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected forbidden.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function decide(int $index, string $decision): void
    {
        DB::table('maintenance_document_decisions')->insert([
            'requirement_id' => $this->fixture['requirement'], 'document_version_id' => $this->fixture['versions'][$index],
            'submitted_by' => $this->fixture['users'][0], 'decision' => $decision,
            'decided_by' => $this->fixture['users'][1], 'decided_at' => '2027-02-10 09:00:00',
            'reason' => 'Synthetic decision fixture.',
        ]);
    }

    private function disk(): \Illuminate\Filesystem\FilesystemAdapter
    {
        return Storage::disk(MaintenanceDocumentFile::DISK);
    }

    private function assertEmptyFiles(): void
    {
        $this->assertDatabaseCount('maintenance_document_files', 0);
        $this->assertDatabaseCount('maintenance_document_file_events', 0);
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_registered_permission_definitions_have_no_role_grants_from_migration(): void
    {
        foreach (array_slice(self::PERMISSIONS, 4) as $name) {
            $this->assertTrue(in_array($name, Permission::query()->whereIn('id', $this->permissionsBefore)->pluck('name')->all(), true));
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090004_register_maintenance_document_file_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_upload_stores_exact_bytes_and_atomic_metadata_audit_without_approval(): void
    {
        $result = $this->upload();
        $file = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertMatchesRegularExpression('/\Afiles\/[0-9a-f-]{36}\.pdf\z/', $file->storage_key);
        $this->assertSame(self::PDF, $this->disk()->get($file->storage_key));
        $this->assertSame(hash('sha256', self::PDF), $file->sha256);
        $this->assertSame(strlen(self::PDF), $file->size_bytes);
        $this->assertSame('application/pdf', $file->mime_type);
        $this->assertSame($this->actor()->id, $file->uploaded_by);
        $this->assertArrayNotHasKey('storage_key', $file->toArray());
        $this->assertArrayNotHasKey('sha256', $file->toArray());
        $event = $file->events()->sole();
        $this->assertSame('uploaded', $event->event);
        $this->assertSame('file_stored', $event->reason_code);
        $this->assertNull(MaintenanceDocumentVersion::query()->findOrFail($this->fixture['versions'][0])->decision);
        $this->assertDatabaseCount('maintenance_document_checks', 0);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_identical_replay_after_decision_does_not_duplicate_file_or_audit(): void
    {
        $first = $this->upload()['row'];
        $this->decide(0, 'approved');
        $replay = $this->upload();
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first->id, $replay['row']->id);
        $this->assertSame([$first->storage_key], $this->disk()->allFiles());
        $this->assertCount(1, $first->events()->get());
        $this->assertFileError('file_already_bound', 409, fn () => $this->upload(bytes: str_replace('Catalog', 'Pages', self::PDF)));
        $this->assertSame(self::PDF, $this->disk()->get($first->storage_key));
    }

    public function test_other_maker_and_missing_upload_permissions_are_forbidden(): void
    {
        $this->assertForbidden(fn () => $this->upload(actor: $this->actor(1)));
        $maker = $this->actor();
        $maker->revokePermissionTo('maintenance.documents.files.upload');
        $this->assertForbidden(fn () => $this->upload(actor: $maker->fresh()));
        $this->assertEmptyFiles();
    }

    public function test_view_and_download_permissions_and_active_account_are_independent(): void
    {
        $file = $this->upload()['row'];
        $reader = $this->actor(1);
        $reader->revokePermissionTo('maintenance.documents.files.download');
        $this->assertForbidden(fn () => $this->download(actor: $reader->fresh()));
        $reader->givePermissionTo('maintenance.documents.files.download');
        $reader->revokePermissionTo('maintenance.documents.view');
        $this->assertForbidden(fn () => $this->download(actor: $reader->fresh()));
        $reader->givePermissionTo('maintenance.documents.view');
        $reader->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $this->assertForbidden(fn () => $this->download(actor: $reader->fresh()));
        $reader->givePermissionTo('maintenance.vehicles.view-all-companies');
        $reader->syncRoles([]);
        $this->assertForbidden(fn () => $this->download(actor: $reader->fresh()));
        $reader->assignRole(Role::query()->findOrFail($this->fixture['role']));
        $this->maintenanceAllCompaniesFixture($reader);
        // Stale initially authorized actor is rechecked from the DB under lock.
        $stale = $reader->fresh();
        DB::table('users')->where('id', $reader->id)->update(['is_active' => false]);
        $this->assertForbidden(fn () => $this->download(actor: $stale));
        $this->assertCount(1, $file->events()->get());
    }

    public function test_invalid_upload_does_not_create_metadata_or_bytes(): void
    {
        try {
            $this->upload(bytes: '<html>not a document</html>');
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertEmptyFiles();
    }

    public function test_decided_version_and_inactive_asset_cannot_receive_new_file(): void
    {
        $this->decide(0, 'rejected');
        $this->assertFileError('version_not_uploadable', 409, fn () => $this->upload());
        DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->update(['is_active' => false]);
        $this->assertFileError('version_not_uploadable', 409, fn () => $this->upload(1));
        $this->assertEmptyFiles();
    }

    public function test_read_only_authorized_download_has_attachment_headers_and_committed_audit(): void
    {
        $file = $this->upload()['row'];
        $this->decide(0, 'approved');
        DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->update(['is_active' => false]);
        $reader = $this->actor(1);
        $reader->revokePermissionTo('maintenance.documents.files.upload');
        $reader->revokePermissionTo('maintenance.vehicles.manage');
        $response = $this->download(actor: $reader->fresh());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::PDF, $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame((string) strlen(self::PDF), $response->headers->get('Content-Length'));
        $this->assertSame('attachment; filename="maintenance-document-'.$file->document_version_id.'.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringNotContainsString($file->storage_key, (string) $response->headers);
        $event = $file->events()->firstOrFail();
        $this->assertSame('download_authorized', $event->event);
        $this->assertSame($reader->id, $event->actor_id);
        $this->assertSame('integrity_verified', $event->reason_code);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_corruption_and_missing_bytes_fail_closed_and_commit_audit(): void
    {
        $file = $this->upload()['row'];
        $this->disk()->put($file->storage_key, str_replace('Catalog', 'CataLog', self::PDF));
        $this->assertFileError('checksum_mismatch', 409, fn () => $this->download());
        $this->assertSame('download_failed', $file->events()->firstOrFail()->event);
        $this->assertSame('checksum_mismatch', $file->events()->firstOrFail()->reason_code);
        $this->assertFileError('checksum_mismatch', 409, fn () => $this->upload());
        $this->disk()->delete($file->storage_key);
        $this->assertFileError('file_missing', 404, fn () => $this->download());
        $this->assertSame('file_missing', $file->events()->firstOrFail()->reason_code);
        $this->assertCount(3, $file->events()->get());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_invalid_storage_key_and_missing_metadata_fail_closed(): void
    {
        $this->assertFileError('file_missing', 404, fn () => $this->download());
        $file = $this->upload()['row'];
        DB::table('maintenance_document_files')->where('id', $file->id)->update(['storage_key' => '../escape.pdf']);
        $this->assertFileError('metadata_invalid', 409, fn () => $this->download());
        $this->assertSame('metadata_invalid', $file->events()->firstOrFail()->reason_code);
    }

    public function test_upload_audit_failure_rolls_back_and_compensates_owned_bytes_then_retry_succeeds(): void
    {
        $dispatcher = MaintenanceDocumentFileEvent::getEventDispatcher();
        MaintenanceDocumentFileEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentFileEvent::created(static function (): void {
            throw new \RuntimeException('Synthetic upload audit failure.');
        });
        try {
            try {
                $this->upload();
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic upload audit failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentFileEvent::setEventDispatcher($dispatcher);
        }
        $this->assertEmptyFiles();
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse($this->upload()['replayed']);
    }

    public function test_download_audit_failure_does_not_return_bytes(): void
    {
        $file = $this->upload()['row'];
        $dispatcher = MaintenanceDocumentFileEvent::getEventDispatcher();
        MaintenanceDocumentFileEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentFileEvent::created(static function (): void {
            throw new \RuntimeException('Synthetic download audit failure.');
        });
        try {
            try {
                $this->download();
                $this->fail('Expected audit failure before response.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic download audit failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentFileEvent::setEventDispatcher($dispatcher);
        }
        $this->assertCount(1, $file->events()->get());
        $this->assertSame(self::PDF, $this->disk()->get($file->storage_key));
        $this->assertSame(self::PDF, $this->download()->getContent());
    }

    public function test_identical_content_on_different_versions_is_not_cross_bound(): void
    {
        $one = $this->upload()['row'];
        $two = $this->upload(1)['row'];
        $this->assertNotSame($one->id, $two->id);
        $this->assertNotSame($one->storage_key, $two->storage_key);
        $this->assertSame($one->sha256, $two->sha256);
        $this->assertCount(2, $this->disk()->allFiles());
        $this->assertSame($this->fixture['versions'][1], $two->document_version_id);
    }

    public function test_outer_transaction_refused_before_filesystem_side_effect(): void
    {
        DB::beginTransaction();
        try {
            try {
                $this->upload();
                $this->fail('Expected outer transaction refusal.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('transaksi tingkat teratas', $exception->getMessage());
            }
        } finally {
            DB::rollBack();
        }
        $this->assertEmptyFiles();
    }

    public function test_unknown_version_raises_not_found_without_storage_side_effects(): void
    {
        try {
            app(AccessMaintenanceDocumentFile::class)->download(max($this->fixture['versions']) + 1000000, $this->actor());
            $this->fail('Expected missing version.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(MaintenanceDocumentVersion::class, $exception->getModel());
        }
        $this->assertEmptyFiles();
    }
}
