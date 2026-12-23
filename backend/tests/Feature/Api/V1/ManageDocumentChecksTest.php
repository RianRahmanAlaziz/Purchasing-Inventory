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
final class ManageDocumentChecksTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PERMISSIONS = [
        'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
        'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
        'maintenance.documents.view', 'maintenance.documents.files.upload',
        'maintenance.documents.files.download',
        'maintenance.documents.evidence.submit', 'maintenance.documents.evidence.decide',
        'maintenance.documents.checks.submit', 'maintenance.documents.checks.decide',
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

    public function test_permission_definitions_registered_without_new_role_grants(): void
    {
        foreach (['maintenance.documents.checks.submit', 'maintenance.documents.checks.decide'] as $name) {
            $this->assertTrue(Permission::query()->whereIn('id', $this->permissionsBefore)->where('name', $name)->exists());
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090010_register_maintenance_document_check_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_satisfactory_check_requires_independent_approval_and_does_not_change_expiry(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted();
        $row = $this->inspect($this->observation($rule, ['document_version_id' => $doc->id, 'result' => 'satisfactory']));
        $check = $row['row'];
        $this->assertFalse($row['replayed']);
        $this->assertSame($doc->id, $check->document_version_id);
        $this->assertSame($this->actor()->id, $check->checked_by);
        $this->assertNull($check->decision);
        $this->assertArrayNotHasKey('idempotency_key', $check->toArray());
        $this->assertArrayNotHasKey('fingerprint', $check->toArray());
        $this->assertSame('unknown', $this->monitor('2027-02-10 09:00:00')['check']['status']);
        $this->assertSame('approved', $this->verify($check)['row']->decision);
        $result = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame('normal', $result['check']['status']);
        $this->assertSame('2027-08-10', $result['check']['target_date']);
        $this->assertSame($check->id, $result['check_id']);
        $this->assertSame('2027-06-01', $result['validity']['target_date']);
        $this->assertSame('2027-06-01', $doc->fresh()->expires_on->toDateString());
        $this->assertDatabaseCount('maintenance_document_decisions', 1);
    }

    public function test_missing_document_can_be_reported_as_completed_inspection_with_issues(): void
    {
        $rule = $this->requiredRule();
        $check = $this->inspect($this->observation($rule))['row'];
        $this->verify($check);
        $row = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame('missing', $row['validity']['status']);
        $this->assertSame('issues_found', $row['check_result']);
        $this->assertSame('normal', $row['check']['status']);
        $this->assertSame('2027-08-10', $row['check']['target_date']);
        $this->assertDatabaseCount('maintenance_document_versions', 0);
    }

    public function test_incomplete_approved_observation_does_not_establish_new_deadline(): void
    {
        $rule = $this->requiredRule();
        $prior = $this->inspect($this->observation($rule, ['check_date' => '2027-02-09']))['row'];
        $this->verify($prior);
        $check = $this->inspect($this->observation($rule, ['result' => 'unable_to_verify']))['row'];
        $this->assertSame($prior->id, $this->monitor('2027-02-10 09:00:00')['check_id']);
        $this->verify($check);
        $row = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame($check->id, $row['check_id']);
        $this->assertSame('check_unable_to_verify', $row['check']['reason_code']);
        $this->assertNull($row['check']['target_date']);
        $this->assertSame('missing', $row['validity']['status']);
    }

    public function test_canonical_submission_replay_and_key_conflict(): void
    {
        $rule = $this->requiredRule();
        $data = $this->observation($rule);
        $check = $this->inspect($data)['row'];
        $this->verify($check);
        $again = $this->inspect(array_replace($data, [
            'rule_version_id' => (string) $rule, 'idempotency_key' => strtoupper($data['idempotency_key']),
            'notes' => '  '.$data['notes'].'  ',
        ]));
        $this->assertTrue($again['replayed']);
        $this->assertSame($check->id, $again['row']->id);
        $this->conflict(fn () => $this->inspect(array_replace($data, ['notes' => 'Different observation.'])));
        $this->conflict(fn () => $this->inspect($data, $this->actor(2)));
        $this->assertDatabaseCount('maintenance_document_checks', 1);
    }

    public function test_permission_separation_and_self_decision_and_fresh_actor(): void
    {
        $rule = $this->requiredRule();
        $reviewer = $this->actor(1);
        $reviewer->revokePermissionTo('maintenance.documents.checks.submit');
        $this->forbidden(fn () => $this->inspect($this->observation($rule), $reviewer->fresh()));
        $check = $this->inspect($this->observation($rule))['row'];
        $this->forbidden(fn () => $this->verify($check, actor: $this->actor()));
        $this->forbidden(fn () => $this->verify($check, false, $this->actor()));
        $stale = $reviewer->fresh();
        DB::table('users')->where('id', $reviewer->id)->update(['is_active' => false]);
        $this->forbidden(fn () => $this->verify($check, actor: $stale));
        $this->assertNull($check->fresh()->decision);
    }

    public function test_linked_document_requires_download_permission_for_checker_and_reviewer(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted();
        $data = $this->observation($rule, ['document_version_id' => $doc->id, 'result' => 'satisfactory']);
        $maker = $this->actor();
        $maker->revokePermissionTo('maintenance.documents.files.download');
        $this->forbidden(fn () => $this->inspect($data, $maker->fresh()));
        $maker->givePermissionTo('maintenance.documents.files.download');
        $check = $this->inspect($data)['row'];
        $reviewer = $this->actor(1);
        $reviewer->revokePermissionTo('maintenance.documents.files.download');
        $this->forbidden(fn () => $this->verify($check, actor: $reviewer->fresh()));
        $this->assertSame('rejected', $this->verify($check, false, $reviewer->fresh())['row']->decision);
    }

    public function test_decision_replay_conflict_and_rejected_observation_does_not_reset(): void
    {
        $rule = $this->requiredRule();
        $check = $this->inspect($this->observation($rule))['row'];
        $first = $this->verify($check, false);
        $again = $this->verify($check, false, reason: '  Synthetic independent inspection review.  ');
        $this->assertTrue($again['replayed']);
        $this->assertSame($first['row']->id, $again['row']->id);
        $this->conflict(fn () => $this->verify($check));
        $this->conflict(fn () => $this->verify($check, false, $this->actor(2)));
        $this->conflict(fn () => $this->verify($check, false, reason: 'Different reason for decision.'));
        $this->assertSame('verified_check_missing', $this->monitor('2027-02-10 09:00:00')['check']['reason_code']);
        $this->assertFalse($this->inspect($this->observation($rule))['replayed']);
    }

    public function test_strict_payload_and_actual_date_validation(): void
    {
        $rule = $this->requiredRule();
        foreach ([
            ['checked_by' => 1], ['owner_company_id' => 1], ['check_date' => '2027-02-30'],
            ['result' => 'complete'], ['notes' => '   '], ['evidence_reference' => '   '], ['idempotency_key' => 'bad'],
            ['check_date' => '2027-02-11'], ['check_date' => '0999-01-01'],
        ] as $change) {
            $this->invalid(fn () => $this->inspect($this->observation($rule, $change)), array_key_first($change));
        }
        $this->invalid(fn () => $this->inspect($this->observation($rule, ['result' => 'satisfactory'])), 'document_version_id');
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_wrong_or_not_yet_effective_rule_cannot_establish_baseline(): void
    {
        $rule = $this->requiredRule();
        $future = $this->requiredRule(['effective_from' => '2027-03-01']);
        $this->conflict(fn () => $this->inspect($this->observation($future)));
        $this->conflict(fn () => $this->inspect($this->observation($rule, ['check_date' => '2026-12-31'])));
        $this->assertFalse($this->inspect($this->observation($rule))['replayed']);
    }

    public function test_historical_check_cannot_link_document_approved_after_actual_date(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted();
        $this->conflict(fn () => $this->inspect($this->observation($rule, [
            'check_date' => '2027-02-09', 'document_version_id' => $doc->id, 'result' => 'satisfactory',
        ])));
        $this->assertFalse($this->inspect($this->observation($rule, ['check_date' => '2027-02-09']))['replayed']);
    }

    public function test_expired_document_is_not_satisfactory_but_can_be_recorded_as_issue(): void
    {
        $rule = $this->requiredRule();
        $doc = $this->accepted($this->data(['expires_on' => '2027-02-01']));
        $this->conflict(fn () => $this->inspect($this->observation($rule, ['document_version_id' => $doc->id, 'result' => 'satisfactory'])));
        $check = $this->inspect($this->observation($rule, ['document_version_id' => $doc->id]))['row'];
        $this->verify($check);
        $row = $this->monitor('2027-02-10 09:00:00');
        $this->assertSame('expired', $row['validity']['status']);
        $this->assertSame('normal', $row['check']['status']);
        $this->assertSame('issues_found', $row['check_result']);
    }

    public function test_competing_same_day_and_older_candidates_cannot_replace_verified_check(): void
    {
        $rule = $this->requiredRule();
        $one = $this->inspect($this->observation($rule))['row'];
        $two = $this->inspect($this->observation($rule, ['result' => 'unable_to_verify']))['row'];
        $older = $this->inspect($this->observation($rule, ['check_date' => '2027-02-09']))['row'];
        $this->verify($one);
        $this->conflict(fn () => $this->verify($two));
        $this->conflict(fn () => $this->verify($older));
        $this->conflict(fn () => $this->inspect($this->observation($rule)));
        $this->verify($two, false);
        $this->verify($older, false);
        $this->assertSame($one->id, $this->monitor('2027-02-10 09:00:00')['check_id']);
    }

    public function test_pinned_interval_changes_only_after_next_verified_observation(): void
    {
        $rule = $this->requiredRule();
        $new = $this->requiredRule(['effective_from' => '2027-03-01', 'check_interval_months' => 12]);
        $old = $this->inspect($this->observation($rule))['row'];
        $this->verify($old);
        $this->travelTo(CarbonImmutable::parse('2027-08-11 09:00:00', 'UTC'));
        $row = $this->monitor('2027-08-11 09:00:00');
        $this->assertSame('overdue', $row['check']['status']);
        $this->assertSame($new, $row['effective_rule_id']);
        $this->assertSame($rule, $row['check_rule_id']);
        $next = $this->inspect($this->observation($new, ['check_date' => '2027-08-11']))['row'];
        $this->verify($next);
        $row = $this->monitor('2027-08-11 09:00:00');
        $this->assertSame($new, $row['check_rule_id']);
        $this->assertSame('2028-08-11', $row['check']['target_date']);
        $this->assertSame('normal', $row['check']['status']);
    }

    public function test_exemption_breaks_continuity_and_inactive_asset_allows_rejection_only(): void
    {
        $rule = $this->requiredRule();
        $this->requiredRule(['effective_from' => '2027-03-01', 'applicability' => 'not_required', 'evidence_reference' => 'Synthetic exception.']);
        $new = $this->requiredRule(['effective_from' => '2027-04-01']);
        $check = $this->inspect($this->observation($rule))['row'];
        $this->travelTo(CarbonImmutable::parse('2027-04-02 09:00:00', 'UTC'));
        $this->conflict(fn () => $this->verify($check));
        $this->verify($check, false);
        $next = $this->inspect($this->observation($new, ['check_date' => '2027-04-02']))['row'];
        DB::table('maintenance_assets')->where('id', $this->fixture['asset'])->update(['is_active' => false]);
        $this->conflict(fn () => $this->verify($next));
        $this->conflict(fn () => $this->inspect($this->observation($new, ['check_date' => '2027-04-02'])));
        $this->assertSame('rejected', $this->verify($next, false)['row']->decision);
    }

    public function test_insert_failures_roll_back_and_allow_retry(): void
    {
        $rule = $this->requiredRule();
        $data = $this->observation($rule);
        $dispatcher = MaintenanceDocumentCheck::getEventDispatcher();
        MaintenanceDocumentCheck::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentCheck::created(static function (): void {
            throw new \RuntimeException('Synthetic check insert failure.');
        });
        try {
            try {
                $this->inspect($data);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic check insert failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentCheck::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('maintenance_document_checks', 0);
        $check = $this->inspect($data)['row'];
        $dispatcher = MaintenanceDocumentCheckDecision::getEventDispatcher();
        MaintenanceDocumentCheckDecision::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentCheckDecision::created(static function (): void {
            throw new \RuntimeException('Synthetic check decision failure.');
        });
        try {
            try {
                $this->verify($check);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic check decision failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentCheckDecision::setEventDispatcher($dispatcher);
        }
        $this->assertNull($check->fresh()->decision);
        $this->assertFalse($this->verify($check)['replayed']);
    }
}
