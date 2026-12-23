<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\AccessMaintenanceDocumentFile;
use App\Domain\Maintenance\Actions\ManageDocumentEvidence;
use App\Domain\Maintenance\Actions\ManageDocumentChecks;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheckDecision;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceDocumentFileEvent;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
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
final class MaintenanceDocumentFileMonitoringApiTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PERMISSIONS = [
        'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
        'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
        'maintenance.documents.view', 'maintenance.documents.files.upload',
        'maintenance.documents.files.download',
        'maintenance.documents.evidence.submit', 'maintenance.documents.evidence.decide',
        'maintenance.documents.checks.submit', 'maintenance.documents.checks.decide',
        'maintenance.documents.rules.propose', 'maintenance.documents.rules.decide',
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
            return ['users' => $users, 'role' => (int) $role->id, 'company' => (int) $company->id,
                'asset' => $asset, 'profile' => $profile, 'requirement' => $req,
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
                    DB::table('maintenance_document_check_decisions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_checks')->where('requirement_id', $f['requirement'])->delete();
                    $files = DB::table('maintenance_document_files')->where('requirement_id', $f['requirement'])->pluck('id');
                    DB::table('maintenance_document_file_events')->whereIn('file_id', $files)->delete();
                    DB::table('maintenance_document_files')->whereIn('id', $files)->delete();
                    DB::table('maintenance_document_decisions')->where('requirement_id', $f['requirement'])->delete();
                    foreach (DB::table('maintenance_document_versions')->where('requirement_id', $f['requirement'])->orderByDesc('id')->pluck('id') as $id) {
                        DB::table('maintenance_document_versions')->where('id', $id)->delete();
                    }
                    DB::table('maintenance_document_rule_decisions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_rule_versions')->where('requirement_id', $f['requirement'])->delete();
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

    private function data(array $changes = []): array
    {
        return array_replace([
            'change_kind' => 'initial', 'previous_version_id' => null,
            'document_number' => 'SYNTHETIC-001', 'document_holder_name' => 'Synthetic holder',
            'issued_on' => '2026-12-10', 'valid_from' => '2026-12-11', 'expires_on' => '2027-06-01',
            'evidence_reference' => 'Synthetic evidence reference.', 'notes' => 'Synthetic document observation.',
            'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function submit(?array $data = null, ?User $actor = null): array
    {
        return app(ManageDocumentEvidence::class)->submit($this->fixture['requirement'], $data ?? $this->data(), $actor ?? $this->actor());
    }

    private function upload(MaintenanceDocumentVersion $doc): MaintenanceDocumentFile
    {
        return app(AccessMaintenanceDocumentFile::class)->upload($doc->id, $this->uploadFile(), $this->actor())['row'];
    }

    private function decide(MaintenanceDocumentVersion $doc, bool $approve = true, ?User $actor = null, string $reason = 'Synthetic independent review.'): array
    {
        return app(ManageDocumentEvidence::class)->decide($doc->id, $approve, ['reason' => $reason], $actor ?? $this->actor(1));
    }

    private function accepted(?array $data = null): MaintenanceDocumentVersion
    {
        $doc = $this->submit($data)['row'];
        $this->upload($doc);
        $this->decide($doc);

        return $doc;
    }

    private function next(MaintenanceDocumentVersion $doc, array $changes = []): array
    {
        return $this->data(array_replace([
            'change_kind' => 'renewal', 'previous_version_id' => $doc->id,
            'valid_from' => '2027-06-10', 'expires_on' => '2027-12-10',
        ], $changes));
    }

    private function conflict(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected document workflow conflict.');
        } catch (DocumentWorkflowConflict $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function forbidden(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function invalid(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function monitor(string $at): array
    {
        return app(ResolveDocumentMonitoring::class)->resolve(
            MaintenanceVehicleProfile::query()->findOrFail($this->fixture['profile']),
            'kir', CarbonImmutable::parse($at, 'UTC')
        );
    }

    private function requiredRule(array $changes = []): int
    {
        $f = $this->fixture;
        $rule = DB::table('maintenance_document_rule_versions')->insertGetId(array_replace([
            'requirement_id' => $f['requirement'], 'effective_from' => '2027-01-01', 'applicability' => 'required',
            'check_interval_months' => 6, 'check_warning_days' => 14, 'expiry_warning_days' => 30,
            'reason' => 'Synthetic rule.', 'proposed_by' => $f['users'][0], 'created_at' => '2026-12-11 02:00:00',
        ], $changes));
        DB::table('maintenance_document_rule_decisions')->insert([
            'requirement_id' => $f['requirement'], 'rule_version_id' => $rule, 'proposed_by' => $f['users'][0],
            'effective_from' => $changes['effective_from'] ?? '2027-01-01', 'decision' => 'approved', 'approved_slot' => 1,
            'decided_by' => $f['users'][1], 'decided_at' => '2026-12-11 03:00:00', 'reason' => 'Synthetic decision.',
        ]);

        return $rule;
    }

    private function observation(int $rule, array $changes = []): array
    {
        return array_replace([
            'rule_version_id' => $rule, 'document_version_id' => null,
            'check_date' => '2027-02-10', 'result' => 'issues_found',
            'evidence_reference' => 'Synthetic inspection evidence.', 'notes' => 'Synthetic inspection observation.',
            'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function inspect(array $data, ?User $actor = null): array
    {
        return app(ManageDocumentChecks::class)->submit($this->fixture['requirement'], $data, $actor ?? $this->actor());
    }

    private function verify(MaintenanceDocumentCheck $check, bool $approve = true, ?User $actor = null, string $reason = 'Synthetic independent inspection review.'): array
    {
        return app(ManageDocumentChecks::class)->decide($check->id, $approve, ['reason' => $reason], $actor ?? $this->actor(1));
    }

    private const BASE = '/api/v1/maintenance';
    private const REASON = ['reason' => 'Synthetic independent HTTP review.'];

    private function signIn(int $index = 0): User
    {
        $actor = $this->actor($index);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function reqPath(string $suffix = ''): string
    {
        return self::BASE.'/document-requirements/'.$this->fixture['requirement'].$suffix;
    }

    private function profilePath(string $suffix = ''): string
    {
        return self::BASE.'/vehicle-profiles/'.$this->fixture['profile'].$suffix;
    }

    private function ruleData(array $changes = []): array
    {
        return array_replace([
            'effective_from' => '2027-03-01', 'applicability' => 'required',
            'check_interval_months' => 6, 'check_warning_days' => 14, 'expiry_warning_days' => 30,
            'reason' => 'Synthetic HTTP rule proposal.', 'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function filePath(MaintenanceDocumentVersion $doc, string $suffix = ''): string
    {
        return self::BASE.'/document-versions/'.$doc->id.'/file'.$suffix;
    }

    private function report(array $filters = []): string
    {
        return self::BASE.'/document-monitoring?'.http_build_query(['company_id' => $this->fixture['company']] + $filters);
    }

    private function multipart(MaintenanceDocumentVersion $doc, array $fields = [], string $bytes = self::PDF)
    {
        return $this->post($this->filePath($doc), ['file' => $this->uploadFile($bytes)] + $fields, ['Accept' => 'application/json']);
    }

    public function test_file_routes_and_report_require_authentication_and_global_scope(): void
    {
        $doc = $this->submit()['row'];
        $this->getJson($this->report())->assertUnauthorized();
        $this->multipart($doc)->assertUnauthorized();
        $this->getJson($this->filePath($doc, '/download'))->assertUnauthorized();
        $this->getJson($this->filePath($doc, '/events'))->assertUnauthorized();
        $actor = $this->actor();
        $actor->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $this->signIn();
        $this->getJson($this->report())->assertForbidden();
        $this->multipart($doc)->assertForbidden();
        $this->getJson($this->filePath($doc, '/download'))->assertForbidden();
        $this->getJson($this->filePath($doc, '/events'))->assertForbidden();
    }

    public function test_multipart_upload_replay_conflict_and_metadata_allowlist(): void
    {
        $doc = $this->submit()['row'];
        $this->signIn();
        $response = $this->multipart($doc)->assertCreated()->assertJsonPath('meta.replayed', false)
            ->assertJsonPath('data.document_version_id', $doc->id)
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonMissingPath('data.storage_key')->assertJsonMissingPath('data.sha256');
        $file = $doc->fresh()->file;
        $this->assertSame($file->id, $response->json('data.id'));
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertStringNotContainsString($file->storage_key, $response->getContent());
        $this->assertStringNotContainsString($file->sha256, $response->getContent());
        $this->multipart($doc)->assertOk()->assertJsonPath('meta.replayed', true)->assertJsonPath('data.id', $file->id);
        $this->multipart($doc, bytes: str_replace('Catalog', 'Pages', self::PDF))->assertConflict()
            ->assertJsonPath('errors.reason_code', 'file_already_bound');
        $this->assertSame([$file->storage_key], Storage::disk(MaintenanceDocumentFile::DISK)->allFiles());
        $this->assertCount(1, $file->events()->get());
        $this->assertNull($doc->fresh()->decision);
    }

    public function test_upload_is_maker_only_and_validates_actual_file_and_unknown_fields(): void
    {
        $doc = $this->submit()['row'];
        $this->signIn(1);
        $this->multipart($doc)->assertForbidden();
        $this->signIn();
        $this->postJson($this->filePath($doc), ['file' => 'not a file'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->multipart($doc, ['storage_key' => '../forged.pdf'])->assertUnprocessable()->assertJsonValidationErrors('storage_key');
        $this->post($this->filePath($doc).'?file_id=1', ['file' => $this->uploadFile()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->multipart($doc, bytes: '<html>not a PDF</html>')->assertUnprocessable()->assertJsonValidationErrors('file');
        $actor = $this->actor();
        $actor->revokePermissionTo('maintenance.documents.files.upload');
        $this->signIn();
        $this->multipart($doc)->assertForbidden();
        $this->assertNull($doc->fresh()->file);
        $this->assertSame([], Storage::disk(MaintenanceDocumentFile::DISK)->allFiles());
    }

    public function test_http_upload_then_approval_and_download_preserve_exact_bytes_and_audit(): void
    {
        $this->signIn();
        $id = $this->postJson($this->reqPath('/versions'), $this->data())->assertCreated()->json('data.id');
        $doc = MaintenanceDocumentVersion::query()->findOrFail($id);
        $this->multipart($doc)->assertCreated();
        $reader = $this->signIn(1);
        $this->postJson(self::BASE.'/document-versions/'.$id.'/approve', self::REASON)->assertCreated();
        $response = $this->get($this->filePath($doc, '/download'))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="maintenance-document-'.$id.'.pdf"')
            ->assertHeader('Content-Length', (string) strlen(self::PDF))
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::PDF, $response->getContent());
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->getJson($this->filePath($doc, '/events'))->assertOk()
            ->assertJsonPath('data.0.event', 'download_authorized')->assertJsonPath('data.0.actor_id', $reader->id)
            ->assertJsonPath('data.1.event', 'uploaded')->assertJsonPath('meta.pagination.total', 2);
    }

    public function test_missing_corrupted_file_and_failed_access_audit(): void
    {
        $doc = $this->submit()['row'];
        $this->signIn(1);
        $this->getJson($this->filePath($doc, '/download'))->assertNotFound()->assertJsonPath('errors.reason_code', 'file_missing');
        $this->getJson($this->filePath($doc, '/events'))->assertNotFound();
        $file = $this->upload($doc);
        Storage::disk(MaintenanceDocumentFile::DISK)->put($file->storage_key, str_replace('Catalog', 'CataLog', self::PDF));
        $this->getJson($this->filePath($doc, '/download'))->assertConflict()->assertJsonPath('errors.reason_code', 'checksum_mismatch');
        Storage::disk(MaintenanceDocumentFile::DISK)->delete($file->storage_key);
        $this->getJson($this->filePath($doc, '/download'))->assertNotFound()->assertJsonPath('errors.reason_code', 'file_missing');
        $this->getJson($this->filePath($doc, '/events').'?event=download_failed&per_page=1&page=2')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.reason_code', 'checksum_mismatch')
            ->assertJsonMissingPath('data.0.storage_key')->assertJsonMissingPath('data.0.sha256');
        $this->assertCount(3, $file->events()->get());
    }

    public function test_download_and_audit_require_separate_permission_and_reject_query_and_head(): void
    {
        $doc = $this->accepted();
        $file = $doc->fresh()->file;
        $reader = $this->actor(1);
        $reader->revokePermissionTo('maintenance.documents.files.download');
        $this->signIn(1);
        $this->getJson($this->filePath($doc, '/download'))->assertForbidden();
        $this->getJson($this->filePath($doc, '/events'))->assertForbidden();
        $this->getJson(self::BASE.'/document-versions/'.$doc->id)->assertOk();
        $reader->givePermissionTo('maintenance.documents.files.download');
        $this->signIn(1);
        $this->getJson($this->filePath($doc, '/download').'?path=bad')->assertUnprocessable();
        $this->call('HEAD', $this->filePath($doc, '/download'), [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(405);
        $this->getJson($this->filePath($doc, '/events').'?event=unknown')->assertUnprocessable();
        $this->getJson($this->filePath($doc, '/events').'?per_page=101')->assertUnprocessable();
        $this->assertCount(1, $file->events()->get());
    }

    public function test_monitoring_includes_all_four_types_and_missing_requirements_without_writes(): void
    {
        $this->signIn();
        $response = $this->getJson($this->report())->assertOk()
            ->assertJsonPath('meta.pagination.total', 4)
            ->assertJsonPath('meta.timezone', 'Asia/Jakarta')
            ->assertJsonPath('meta.scope', 'global_read_provisional')
            ->assertJsonPath('data.0.document_type', 'kir')
            ->assertJsonPath('data.0.validity.reason_code', 'effective_rule_missing')
            ->assertJsonPath('data.1.requirement_id', null)
            ->assertJsonPath('data.1.validity.reason_code', 'requirement_missing')
            ->assertJsonPath('data.1.check.status', 'unknown')
            ->assertJsonPath('data.3.document_type', 'insurance');
        $this->assertSame(['kir', 'stnk_registration', 'stnk_annual', 'insurance'], array_column($response->json('data'), 'document_type'));
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseCount('maintenance_document_requirements', 1);
        $this->assertDatabaseCount('maintenance_document_rule_versions', 0);
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_monitoring_separates_expired_document_from_normal_check_and_hides_sensitive_data(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted($this->data(['expires_on' => '2027-02-01']));
        $check = $this->inspect($this->observation($rule, ['document_version_id' => $doc->id]))['row'];
        $this->verify($check);
        $this->signIn();
        $response = $this->getJson($this->report(['document_type' => 'kir', 'validity_status' => 'expired', 'check_status' => 'normal']))
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.document_version_id', $doc->id)
            ->assertJsonPath('data.0.validity.target_date', '2027-02-01')
            ->assertJsonPath('data.0.check.target_date', '2027-08-10')
            ->assertJsonPath('data.0.check_result', 'issues_found')
            ->assertJsonMissingPath('data.0.document_number')->assertJsonMissingPath('data.0.document_holder_name')
            ->assertJsonMissingPath('data.0.evidence_reference')->assertJsonMissingPath('data.0.notes');
        $this->assertStringNotContainsString('SYNTHETIC-001', $response->getContent());
        $this->assertStringNotContainsString($doc->fresh()->file->storage_key, $response->getContent());
        $this->getJson($this->report(['validity_status' => 'valid', 'check_status' => 'normal']))
            ->assertOk()->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_monitoring_filters_before_pagination_with_stable_type_order(): void
    {
        $this->requiredRule();
        $this->signIn();
        $this->getJson($this->report(['validity_status' => 'unknown', 'per_page' => 2, 'page' => 1]))
            ->assertOk()->assertJsonPath('meta.pagination.total', 3)->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonPath('data.0.document_type', 'stnk_registration')->assertJsonPath('data.1.document_type', 'stnk_annual');
        $this->getJson($this->report(['validity_status' => 'unknown', 'per_page' => 2, 'page' => 2]))
            ->assertOk()->assertJsonPath('meta.pagination.total', 3)->assertJsonPath('data.0.document_type', 'insurance')
            ->assertJsonCount(1, 'data');
        $this->getJson($this->report(['applicability' => 'required', 'check_status' => 'unknown']))
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.document_type', 'kir');
    }

    public function test_monitoring_inactive_asset_and_company_profile_filters(): void
    {
        DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->update(['is_active' => false]);
        $this->signIn();
        $this->getJson($this->report())->assertOk()->assertJsonPath('meta.pagination.total', 4)
            ->assertJsonPath('data.0.asset_active', false)->assertJsonPath('data.0.owner_company_id', $this->fixture['company']);
        $this->getJson($this->report(['asset_active' => 0, 'vehicle_profile_id' => $this->fixture['profile'], 'asset_type' => 'vehicle']))
            ->assertOk()->assertJsonPath('meta.pagination.total', 4);
        $this->getJson($this->report(['asset_active' => 1]))->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson($this->report(['asset_type' => 'heavy_equipment']))->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson(self::BASE.'/document-monitoring?company_id=999999999')->assertForbidden();
    }

    public function test_monitoring_two_profiles_and_exact_filtered_total(): void
    {
        $this->signIn();
        // Report-only synthetic additional profile; rollback even on assertion failure.
        DB::beginTransaction();
        try {
            $asset = (array) DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->first();
            unset($asset['id']);
            $asset['sequence_number'] = 2;
            $asset['asset_code'] = 'DOCREPORT-'.Str::upper(Str::random(16));
            $asset['asset_type'] = 'heavy_equipment';
            $assetId = DB::table('maintenance_assets')->insertGetId($asset);
            $profile = (array) DB::table('maintenance_vehicle_profiles')->where('id', $this->fixture['profile'])->first();
            unset($profile['id']);
            $profile['asset_id'] = $assetId;
            $profile['meter_mode'] = 'hourmeter_hours';
            $profileId = DB::table('maintenance_vehicle_profiles')->insertGetId($profile);
            $this->getJson($this->report(['document_type' => 'insurance', 'per_page' => 1, 'page' => 2]))
                ->assertOk()->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.vehicle_profile_id', $profileId)
                ->assertJsonPath('data.0.asset_type', 'heavy_equipment');
            $this->getJson($this->report(['asset_type' => 'heavy_equipment']))->assertOk()
                ->assertJsonPath('meta.pagination.total', 4)->assertJsonPath('data.0.requirement_id', null);
        } finally {
            DB::rollBack();
        }
    }

    public function test_monitoring_read_only_permission_and_strict_filters(): void
    {
        $actor = $this->actor();
        $actor->syncPermissions(['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.documents.view']);
        $this->signIn();
        $this->getJson($this->report())->assertOk();
        foreach ([
            ['as_of' => '2027-02-01'], ['document_type' => 'other'], ['validity_status' => 'pending'],
            ['check_status' => 'expired'], ['applicability' => 'optional'], ['asset_active' => 'yes'],
            ['page' => 0], ['per_page' => 101], ['vehicle_profile_id' => 0],
        ] as $filter) {
            $this->getJson($this->report($filter))->assertUnprocessable()->assertJsonValidationErrors(array_key_first($filter));
        }
        $this->postJson(self::BASE.'/document-monitoring', [])->assertStatus(405);
        $actor->revokePermissionTo('maintenance.documents.view');
        $this->signIn();
        $this->getJson($this->report())->assertForbidden();
    }
}
