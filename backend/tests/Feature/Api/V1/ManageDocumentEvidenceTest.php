<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\AccessMaintenanceDocumentFile;
use App\Domain\Maintenance\Actions\ManageDocumentEvidence;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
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
final class ManageDocumentEvidenceTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PERMISSIONS = [
        'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
        'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
        'maintenance.documents.view', 'maintenance.documents.files.upload',
        'maintenance.documents.files.download',
        'maintenance.documents.evidence.submit', 'maintenance.documents.evidence.decide',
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

    private function requiredRule(): void
    {
        $f = $this->fixture;
        $rule = DB::table('maintenance_document_rule_versions')->insertGetId([
            'requirement_id' => $f['requirement'], 'effective_from' => '2027-01-01', 'applicability' => 'required',
            'check_interval_months' => 6, 'check_warning_days' => 14, 'expiry_warning_days' => 30,
            'reason' => 'Synthetic rule.', 'proposed_by' => $f['users'][0], 'created_at' => '2026-12-11 02:00:00',
        ]);
        DB::table('maintenance_document_rule_decisions')->insert([
            'requirement_id' => $f['requirement'], 'rule_version_id' => $rule, 'proposed_by' => $f['users'][0],
            'effective_from' => '2027-01-01', 'decision' => 'approved', 'approved_slot' => 1,
            'decided_by' => $f['users'][1], 'decided_at' => '2026-12-11 03:00:00', 'reason' => 'Synthetic decision.',
        ]);
    }

    public function test_permission_definitions_registered_without_new_role_grants(): void
    {
        foreach (['maintenance.documents.evidence.submit', 'maintenance.documents.evidence.decide'] as $name) {
            $this->assertTrue(Permission::query()->whereIn('id', $this->permissionsBefore)->where('name', $name)->exists());
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090008_register_maintenance_document_evidence_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_initial_submission_stamps_owner_and_is_pending_until_file_and_review(): void
    {
        $this->requiredRule();
        $result = $this->submit();
        $doc = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame($this->fixture['company'], $doc->owner_company_id);
        $this->assertSame($this->actor()->id, $doc->submitted_by);
        $this->assertNull($doc->decision);
        $this->assertNull($doc->file);
        $this->assertArrayNotHasKey('idempotency_key', $doc->toArray());
        $this->assertArrayNotHasKey('fingerprint', $doc->toArray());
        $this->assertSame('missing', $this->monitor('2027-02-10 09:00:00')['validity']['status']);
        $this->conflict(fn () => $this->decide($doc));
        $file = $this->upload($doc);
        $this->assertNull($doc->fresh()->decision);
        $this->assertSame('missing', $this->monitor('2027-02-10 09:00:00')['validity']['status']);
        $decision = $this->decide($doc);
        $this->assertFalse($decision['replayed']);
        $this->assertSame('approved', $decision['row']->decision);
        $this->assertSame($this->actor(1)->id, $decision['row']->decided_by);
        $row = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame($doc->id, $row['document_version_id']);
        $this->assertSame('valid', $row['validity']['status']);
        $this->assertSame('unknown', $row['check']['status']);
        $this->assertCount(1, $file->events()->get());
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_submission_replay_is_canonical_and_does_not_create_second_version(): void
    {
        $data = $this->data();
        $doc = $this->submit($data)['row'];
        $this->upload($doc);
        $this->decide($doc);
        $again = $this->submit(array_replace($data, [
            'idempotency_key' => strtoupper($data['idempotency_key']), 'document_number' => '  SYNTHETIC-001  ',
            'expires_at_utc' => null, 'expiry_timezone' => null,
        ]));
        $this->assertTrue($again['replayed']);
        $this->assertSame($doc->id, $again['row']->id);
        $this->conflict(fn () => $this->submit(array_replace($data, ['notes' => 'Different observation.'])));
        $this->conflict(fn () => $this->submit($data, $this->actor(2)));
        $this->assertDatabaseCount('maintenance_document_versions', 1);
    }

    public function test_submission_rejects_forged_owner_actor_and_invalid_dates(): void
    {
        foreach ([
            ['owner_company_id' => 1], ['submitted_by' => 1], ['expires_on' => '2027-02-30'],
            ['issued_on' => '2027-02-11'], ['notes' => '   '],
            ['valid_from' => '0999-01-01'], ['previous_version_id' => 1],
        ] as $change) {
            $this->invalid(fn () => $this->submit($this->data($change)), array_key_first($change));
        }
        $this->invalid(fn () => $this->submit($this->data(['expires_on' => '2026-12-01'])), 'expires_on');
        $this->invalid(fn () => $this->submit($this->data(['expiry_timezone' => 'Asia/Jakarta'])), 'expires_at_utc');
        $this->invalid(fn () => $this->submit($this->data(['expires_at_utc' => '2027-05-31 01:00:00', 'expiry_timezone' => 'Asia/Jakarta'])), 'expires_at_utc');
        $this->assertDatabaseCount('maintenance_document_versions', 0);
    }

    public function test_incomplete_dates_remain_pending_and_cannot_be_approved_even_with_file(): void
    {
        $doc = $this->submit($this->data(['expires_on' => null]))['row'];
        $this->upload($doc);
        $this->conflict(fn () => $this->decide($doc));
        $this->assertNull($doc->fresh()->decision);
        $this->assertSame('rejected', $this->decide($doc, false)['row']->decision);
        $this->assertNotSame($doc->id, $this->accepted()->id);
    }

    public function test_separate_permissions_self_decision_and_fresh_actor(): void
    {
        $maker = $this->actor();
        $reviewer = $this->actor(1);
        $reviewer->revokePermissionTo('maintenance.documents.evidence.submit');
        $this->forbidden(fn () => $this->submit(actor: $reviewer->fresh()));
        $doc = $this->submit()['row'];
        $this->upload($doc);
        $this->forbidden(fn () => $this->decide($doc, actor: $maker));
        $this->forbidden(fn () => $this->decide($doc, false, $maker));
        $reviewer->revokePermissionTo('maintenance.documents.files.download');
        $this->forbidden(fn () => $this->decide($doc, actor: $reviewer->fresh()));
        $reviewer->givePermissionTo('maintenance.documents.files.download');
        $stale = $reviewer->fresh();
        DB::table('users')->where('id', $reviewer->id)->update(['is_active' => false]);
        $this->forbidden(fn () => $this->decide($doc, actor: $stale));
        $this->assertNull($doc->fresh()->decision);
    }

    public function test_decision_replay_and_conflicting_reviewer_outcome_or_reason(): void
    {
        $doc = $this->accepted();
        $first = $doc->fresh()->decision;
        $again = $this->decide($doc, reason: '  Synthetic independent review.  ');
        $this->assertTrue($again['replayed']);
        $this->assertSame($first->id, $again['row']->id);
        $this->conflict(fn () => $this->decide($doc, false));
        $this->conflict(fn () => $this->decide($doc, actor: $this->actor(2)));
        $this->conflict(fn () => $this->decide($doc, reason: 'Different independent reason.'));
        $this->assertCount(1, $doc->requirement->documentVersions()->get());
    }

    public function test_renewal_approval_preserves_gap_and_check_state(): void
    {
        $this->requiredRule();
        $first = $this->accepted();
        $renewal = $this->accepted($this->next($first));
        $row = $this->monitor('2027-06-05 01:00:00');
        $this->assertSame($first->id, $row['document_version_id']);
        $this->assertSame($renewal->id, $row['future_document_version_id']);
        $this->assertSame('expired', $row['validity']['status']);
        $this->assertSame('unknown', $row['check']['status']);
        $row = $this->monitor('2027-06-09 17:00:00');
        $this->assertSame($renewal->id, $row['document_version_id']);
        $this->assertSame('valid', $row['validity']['status']);
        $this->assertSame('2027-06-01', $first->fresh()->expires_on->toDateString());
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_competing_candidates_cannot_fork_approved_chain(): void
    {
        $first = $this->accepted();
        $one = $this->submit($this->next($first))['row'];
        $two = $this->submit($this->next($first, ['valid_from' => '2027-07-01']))['row'];
        $this->upload($one);
        $this->upload($two);
        $this->decide($one);
        $this->conflict(fn () => $this->decide($two));
        $this->assertSame('rejected', $this->decide($two, false)['row']->decision);
        $this->conflict(fn () => $this->submit($this->next($first)));
        $this->conflict(fn () => $this->submit());
        $this->assertDatabaseCount('maintenance_document_decisions', 3);
    }

    public function test_correction_same_start_preserves_history_and_changed_start_is_rejected(): void
    {
        $this->requiredRule();
        $first = $this->accepted();
        $this->conflict(fn () => $this->submit($this->next($first, [
            'change_kind' => 'correction', 'valid_from' => '2026-12-12',
        ])));
        $corrected = $this->accepted($this->next($first, [
            'change_kind' => 'correction', 'valid_from' => '2026-12-11', 'expires_on' => '2027-02-01',
        ]));
        $this->assertSame($corrected->id, $this->monitor('2027-02-10 09:00:00')['document_version_id']);
        $this->assertSame('expired', $this->monitor('2027-02-10 09:00:00')['validity']['status']);
        $this->assertSame('2027-06-01', $first->fresh()->expires_on->toDateString());
    }

    public function test_exact_timestamp_source_zone_and_start_order(): void
    {
        $this->requiredRule();
        $doc = $this->accepted($this->data([
            'valid_from' => '2027-02-11', 'valid_from_at_utc' => '2027-02-11 05:00:00', 'valid_from_timezone' => 'Asia/Jakarta',
            'expires_on' => '2027-02-12', 'expires_at_utc' => '2027-02-12 05:00:00', 'expiry_timezone' => 'Asia/Jakarta',
        ]));
        $this->assertSame('not_yet_valid', $this->monitor('2027-02-11 04:59:59')['validity']['status']);
        $this->assertSame('expired', $this->monitor('2027-02-12 05:00:00')['validity']['status']);
        $this->conflict(fn () => $this->submit($this->next($doc, ['valid_from' => '2027-02-11'])));
    }

    public function test_corrupted_missing_file_or_invalid_upload_audit_blocks_approval(): void
    {
        $doc = $this->submit()['row'];
        $file = $this->upload($doc);
        $disk = Storage::disk(MaintenanceDocumentFile::DISK);
        $disk->put($file->storage_key, str_replace('Catalog', 'CataLog', self::PDF));
        $this->conflict(fn () => $this->decide($doc));
        $disk->delete($file->storage_key);
        $this->conflict(fn () => $this->decide($doc));
        $disk->put($file->storage_key, self::PDF);
        DB::table('maintenance_document_file_events')->where('file_id', $file->id)->update(['reason_code' => 'invalid_audit']);
        $this->conflict(fn () => $this->decide($doc));
        $this->assertNull($doc->fresh()->decision);
    }

    public function test_inactive_asset_blocks_approval_and_submission_but_rejection_remains_possible(): void
    {
        $doc = $this->submit()['row'];
        $this->upload($doc);
        DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->update(['is_active' => false]);
        $this->conflict(fn () => $this->submit());
        $this->conflict(fn () => $this->decide($doc));
        $this->assertSame('rejected', $this->decide($doc, false)['row']->decision);
    }

    public function test_decision_insert_failure_rolls_back_without_deleting_file_then_retry_succeeds(): void
    {
        $doc = $this->submit()['row'];
        $file = $this->upload($doc);
        $dispatcher = MaintenanceDocumentDecision::getEventDispatcher();
        MaintenanceDocumentDecision::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentDecision::created(static function (): void {
            throw new \RuntimeException('Synthetic document decision failure.');
        });
        try {
            try {
                $this->decide($doc);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic document decision failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentDecision::setEventDispatcher($dispatcher);
        }
        $this->assertNull($doc->fresh()->decision);
        $this->assertSame(self::PDF, Storage::disk(MaintenanceDocumentFile::DISK)->get($file->storage_key));
        $this->assertFalse($this->decide($doc)['replayed']);
    }

    public function test_submission_insert_failure_rolls_back_and_same_key_can_retry(): void
    {
        $data = $this->data();
        $dispatcher = MaintenanceDocumentVersion::getEventDispatcher();
        MaintenanceDocumentVersion::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentVersion::created(static function (): void {
            throw new \RuntimeException('Synthetic document submission failure.');
        });
        try {
            try {
                $this->submit($data);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic document submission failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentVersion::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('maintenance_document_versions', 0);
        $this->assertFalse($this->submit($data)['replayed']);
    }
}
