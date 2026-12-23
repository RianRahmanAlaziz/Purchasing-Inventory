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
final class MaintenanceDocumentWorkflowApiTest extends TestCase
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

    public function test_guest_inactive_no_role_and_missing_global_scope_cannot_read_or_mutate(): void
    {
        $this->getJson($this->reqPath())->assertUnauthorized();
        $this->postJson($this->reqPath('/versions'), $this->data())->assertUnauthorized();
        $actor = $this->actor();
        $actor->syncRoles([]);
        $this->signIn();
        $this->getJson($this->reqPath())->assertForbidden();
        $actor->assignRole(Role::query()->findOrFail($this->fixture['role']));
        $this->maintenanceAllCompaniesFixture($actor);
        DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
        $this->signIn();
        $this->getJson($this->reqPath())->assertForbidden();
        DB::table('users')->where('id', $actor->id)->update(['is_active' => true]);
        $actor->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $this->signIn();
        $this->getJson($this->reqPath())->assertForbidden();
        $this->postJson($this->reqPath('/versions'), $this->data())->assertForbidden();
    }

    public function test_read_only_document_permission_cannot_submit_or_decide(): void
    {
        $rule = $this->requiredRule();
        $actor = $this->actor();
        $actor->syncPermissions(['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.documents.view']);
        $this->signIn();
        $this->getJson($this->reqPath('/rules'))->assertOk()->assertJsonPath('data.0.id', $rule);
        $this->postJson($this->profilePath('/document-rules/kir'), $this->ruleData())->assertForbidden();
        $this->postJson($this->reqPath('/versions'), $this->data())->assertForbidden();
        $this->postJson($this->reqPath('/checks'), $this->observation($rule))->assertForbidden();
        $this->postJson(self::BASE.'/document-rules/'.$rule.'/reject', self::REASON)->assertForbidden();
    }

    public function test_requirement_list_and_detail_are_scoped_and_strict(): void
    {
        $this->signIn();
        $this->getJson($this->profilePath('/document-requirements?document_type=kir'))
            ->assertOk()->assertJsonPath('data.0.id', $this->fixture['requirement'])
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('meta.scope', 'global_read_provisional');
        $this->getJson($this->profilePath('/document-requirements?document_type=insurance'))
            ->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson($this->reqPath())->assertOk()->assertJsonPath('data.document_type', 'kir');
        $this->getJson($this->reqPath('?other=1'))->assertUnprocessable();
        $this->getJson($this->profilePath('/document-requirements?document_type=unknown'))->assertUnprocessable();
        $this->getJson($this->profilePath('/document-requirements?per_page=101'))->assertUnprocessable();
        $this->getJson(self::BASE.'/document-requirements/999999999')->assertNotFound();
    }

    public function test_rule_proposal_replay_self_decision_and_approval(): void
    {
        $this->signIn();
        $payload = $this->ruleData();
        $path = $this->profilePath('/document-rules/kir');
        $created = $this->postJson($path, $payload)->assertCreated()
            ->assertJsonPath('meta.replayed', false)->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.idempotency_key')->assertJsonMissingPath('data.fingerprint');
        $id = $created->json('data.id');
        $detail = self::BASE.'/document-rules/'.$id;
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('meta.replayed', true)->assertJsonPath('data.id', $id);
        $this->postJson($path, array_replace($payload, ['check_interval_months' => 7]))->assertConflict();
        $this->postJson($detail.'/approve', self::REASON)->assertForbidden();
        $this->postJson($detail.'/reject', self::REASON)->assertForbidden();
        $reviewer = $this->signIn(1);
        $this->postJson($detail.'/approve', self::REASON)->assertCreated()
            ->assertJsonPath('data.decision', 'approved')->assertJsonPath('data.decided_by', $reviewer->id);
        $this->postJson($detail.'/approve', self::REASON)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($detail.'/reject', self::REASON)->assertConflict();
        $this->getJson($detail)->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reason', $payload['reason'])->assertJsonPath('data.decision.reason', self::REASON['reason']);
    }

    public function test_rule_status_filter_pagination_and_rejection(): void
    {
        $this->signIn();
        $path = $this->profilePath('/document-rules/kir');
        $one = $this->postJson($path, $this->ruleData())->assertCreated()->json('data.id');
        $two = $this->postJson($path, $this->ruleData())->assertCreated()->json('data.id');
        $this->signIn(1);
        $this->postJson(self::BASE.'/document-rules/'.$one.'/reject', self::REASON)->assertCreated()->assertJsonPath('data.decision', 'rejected');
        $this->getJson($this->reqPath('/rules?status=pending&per_page=1'))->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $two)
            ->assertJsonMissingPath('data.0.reason')->assertJsonMissingPath('data.0.evidence_reference');
        $this->getJson($this->reqPath('/rules?status=rejected'))->assertOk()->assertJsonPath('data.0.id', $one)
            ->assertJsonMissingPath('data.0.decision.reason');
        $this->getJson($this->reqPath('/rules?status=unknown'))->assertUnprocessable();
        $this->getJson($this->reqPath('/rules?page=0'))->assertUnprocessable();
    }

    public function test_version_submission_replay_requires_file_and_reviewer_download_permission(): void
    {
        $this->signIn();
        $payload = $this->data();
        $id = $this->postJson($this->reqPath('/versions'), $payload)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.file', null)
            ->assertJsonPath('data.owner_company_id', $this->fixture['company'])->json('data.id');
        $detail = self::BASE.'/document-versions/'.$id;
        $this->postJson($this->reqPath('/versions'), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($detail.'/approve', self::REASON)->assertForbidden();
        $reviewer = $this->signIn(1);
        $this->postJson($detail.'/approve', self::REASON)->assertConflict();
        $file = $this->upload(MaintenanceDocumentVersion::query()->findOrFail($id));
        $reviewer->revokePermissionTo('maintenance.documents.files.download');
        $this->signIn(1);
        $this->postJson($detail.'/approve', self::REASON)->assertForbidden();
        $reviewer->givePermissionTo('maintenance.documents.files.download');
        $this->signIn(1);
        $this->postJson($detail.'/approve', self::REASON)->assertCreated()->assertJsonPath('data.decision', 'approved');
        $this->postJson($detail.'/approve', self::REASON)->assertOk()->assertJsonPath('meta.replayed', true);
        $response = $this->getJson($detail)->assertOk()
            ->assertJsonPath('data.document_number', $payload['document_number'])
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.file.id', $file->id)
            ->assertJsonMissingPath('data.file.storage_key')->assertJsonMissingPath('data.file.sha256')
            ->assertJsonMissingPath('data.idempotency_key')->assertJsonMissingPath('data.fingerprint');
        $this->assertStringNotContainsString($file->storage_key, $response->getContent());
        $this->assertStringNotContainsString($file->sha256, $response->getContent());
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
    }

    public function test_version_history_filters_and_sensitive_details_only_on_detail(): void
    {
        $this->signIn();
        $one = $this->postJson($this->reqPath('/versions'), $this->data())->assertCreated()->json('data.id');
        $two = $this->postJson($this->reqPath('/versions'), $this->data())->assertCreated()->json('data.id');
        $this->signIn(1);
        $this->postJson(self::BASE.'/document-versions/'.$one.'/reject', self::REASON)->assertCreated();
        $this->getJson($this->reqPath('/versions?status=pending&change_kind=initial'))->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $two)
            ->assertJsonMissingPath('data.0.document_number')->assertJsonMissingPath('data.0.document_holder_name')
            ->assertJsonMissingPath('data.0.evidence_reference')->assertJsonMissingPath('data.0.notes');
        $this->getJson($this->reqPath('/versions?status=rejected'))->assertOk()->assertJsonPath('data.0.id', $one);
        $this->getJson($this->reqPath('/versions?change_kind=invalid'))->assertUnprocessable();
        $this->getJson(self::BASE.'/document-versions/'.$two)->assertOk()->assertJsonPath('data.document_number', 'SYNTHETIC-001');
    }

    public function test_check_submission_and_approval_update_baseline_not_validity(): void
    {
        $rule = $this->requiredRule();
        $this->signIn();
        $payload = $this->observation($rule);
        $id = $this->postJson($this->reqPath('/checks'), $payload)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.fingerprint')->json('data.id');
        $detail = self::BASE.'/document-checks/'.$id;
        $this->postJson($this->reqPath('/checks'), $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($detail.'/approve', self::REASON)->assertForbidden();
        $this->assertSame('unknown', $this->monitor('2027-02-10 09:00:00')['check']['status']);
        $this->signIn(1);
        $this->postJson($detail.'/approve', self::REASON)->assertCreated()->assertJsonPath('data.decision', 'approved');
        $this->postJson($detail.'/approve', self::REASON)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($detail.'/reject', self::REASON)->assertConflict();
        $this->getJson($detail)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.notes', $payload['notes']);
        $this->getJson($this->reqPath('/checks?status=approved&result=issues_found'))->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.notes')->assertJsonMissingPath('data.0.evidence_reference');
        $row = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame('2027-08-10', $row['check']['target_date']);
        $this->assertSame('missing', $row['validity']['status']);
    }

    public function test_check_rejection_and_linked_document_permission(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted();
        $this->signIn();
        $payload = $this->observation($rule, ['document_version_id' => $doc->id, 'result' => 'satisfactory']);
        $maker = $this->actor();
        $maker->revokePermissionTo('maintenance.documents.files.download');
        $this->signIn();
        $this->postJson($this->reqPath('/checks'), $payload)->assertForbidden();
        $maker->givePermissionTo('maintenance.documents.files.download');
        $this->signIn();
        $id = $this->postJson($this->reqPath('/checks'), $payload)->assertCreated()->json('data.id');
        $reviewer = $this->actor(1);
        $reviewer->revokePermissionTo('maintenance.documents.files.download');
        $this->signIn(1);
        $this->postJson(self::BASE.'/document-checks/'.$id.'/approve', self::REASON)->assertForbidden();
        $this->postJson(self::BASE.'/document-checks/'.$id.'/reject', self::REASON)->assertCreated();
        $this->getJson($this->reqPath('/checks?status=rejected'))->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertSame('unknown', $this->monitor('2027-02-10 09:00:00')['check']['status']);
    }

    public function test_unknown_fields_query_and_invalid_domain_payload_return_422_without_mutation(): void
    {
        $rule = $this->requiredRule();
        $this->signIn();
        $this->postJson($this->profilePath('/document-rules/kir'), $this->ruleData(['created_by' => 1]))->assertUnprocessable()->assertJsonValidationErrors('created_by');
        $this->postJson($this->profilePath('/document-rules/other'), $this->ruleData())->assertUnprocessable()->assertJsonValidationErrors('document_type');
        $this->postJson($this->reqPath('/versions'), $this->data(['owner_company_id' => 1]))->assertUnprocessable()->assertJsonValidationErrors('owner_company_id');
        $this->postJson($this->reqPath('/versions?notes=x'), $this->data())->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->postJson($this->reqPath('/checks'), $this->observation($rule, ['check_date' => '2027-02-11']))->assertUnprocessable()->assertJsonValidationErrors('check_date');
        $this->postJson($this->reqPath('/checks'), $this->observation($rule, ['result' => 'satisfactory']))->assertUnprocessable()->assertJsonValidationErrors('document_version_id');
        $this->assertDatabaseCount('maintenance_document_versions', 0);
        $this->assertDatabaseCount('maintenance_document_checks', 0);
        $this->assertDatabaseCount('maintenance_document_rule_versions', 1);
    }

    public function test_missing_records_and_no_edit_delete_endpoints(): void
    {
        $this->signIn();
        foreach (['document-rules', 'document-versions', 'document-checks'] as $segment) {
            $this->getJson(self::BASE.'/'.$segment.'/999999999')->assertNotFound();
            $this->postJson(self::BASE.'/'.$segment.'/999999999/approve', self::REASON)->assertNotFound();
        }
        $id = $this->postJson($this->reqPath('/versions'), $this->data())->assertCreated()->json('data.id');
        $this->patchJson(self::BASE.'/document-versions/'.$id, ['notes' => 'not allowed'])->assertStatus(405);
        $this->deleteJson(self::BASE.'/document-versions/'.$id)->assertStatus(405);
        $this->assertDatabaseCount('maintenance_document_versions', 1);
    }

    public function test_history_page_totals_before_pagination_and_stable_order(): void
    {
        $this->signIn();
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->postJson($this->reqPath('/versions'), $this->data())->assertCreated()->json('data.id');
        }
        $this->signIn(1);
        $this->postJson(self::BASE.'/document-versions/'.$ids[1].'/reject', self::REASON)->assertCreated();
        $this->getJson($this->reqPath('/versions?status=pending&per_page=1&page=1'))->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonPath('data.0.id', $ids[2]);
        $this->getJson($this->reqPath('/versions?status=pending&per_page=1&page=2'))->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.id', $ids[0]);
    }
}
