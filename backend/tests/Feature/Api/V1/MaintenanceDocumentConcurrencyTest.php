<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\AccessMaintenanceDocumentFile;
use App\Domain\Maintenance\Actions\ManageDocumentEvidence;
use App\Domain\Maintenance\Actions\ManageDocumentRules;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\File;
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

/** Committed fixtures and isolated shared local disk; purchasing_test only, serial. */
final class MaintenanceDocumentConcurrencyTest extends TestCase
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
    private ?string $raceRoot = null;
    private array $inventoryBefore = [];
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
        $this->raceRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-doc-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->raceRoot, 0700));
        config(['filesystems.disks.maintenance_private.root' => $this->raceRoot]);
        Storage::forgetDisk(MaintenanceDocumentFile::DISK);
        $this->inventoryBefore = $this->inventoryCounts();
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
            if ($this->fixture !== []) {
                $this->assertSame($this->inventoryBefore, $this->inventoryCounts());
            }
        } finally {
            Storage::forgetDisk(MaintenanceDocumentFile::DISK);
            if ($this->raceRoot !== null && is_dir($this->raceRoot)) {
                File::deleteDirectory($this->raceRoot);
            }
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

    private function inventoryCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(),
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances']);
    }

    private function race(array $payloads): array
    {
        $c = config('database.connections.mysql');
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'],
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array',
        ];
        $barrier = $this->raceRoot.DIRECTORY_SEPARATOR.'barrier-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_document_race.php'),
                    (string) ($payload['actor_id'] ?? $this->fixture['users'][0]),
                    $this->raceRoot, $barrier, (string) $index, '2027-02-10 09:00:00',
                ], base_path(), $env, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 120);
                $processes[] = $process;
                $process->start();
            }
            $deadline = hrtime(true) + 60_000_000_000;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    $signal = $barrier.'.ready.'.$index;
                    clearstatcache(true, $signal);
                    $present = is_file($signal);
                    $ready = $present && $ready;
                    if (! $process->isRunning()) {
                        $this->fail('Document worker exited early: '.$process->getErrorOutput().' '.$process->getOutput());
                    }
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            $this->assertTrue($ready, 'Document workers did not reach barrier: '.json_encode(
                array_map(fn (Process $p) => [$p->getStatus(), $p->getErrorOutput()], $processes), JSON_THROW_ON_ERROR));
            $this->assertNotFalse(file_put_contents($barrier.'.go', 'go'));

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $index => $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                $signal = $barrier.'.ready.'.$index;
                clearstatcache(true, $signal);
                if (is_file($signal)) {
                    unlink($signal);
                }
            }
            clearstatcache(true, $barrier.'.go');
            if (is_file($barrier.'.go')) {
                unlink($barrier.'.go');
            }
        }
    }

    private function statuses(array $results, array $expected): void
    {
        $actual = array_column($results, 'status');
        sort($actual);
        $this->assertSame($expected, $actual, json_encode($results, JSON_THROW_ON_ERROR));
    }

    private function uploadPayload(MaintenanceDocumentVersion $doc, string $bytes = self::PDF): array
    {
        return ['operation' => 'upload', 'id' => $doc->id, 'bytes' => base64_encode($bytes)];
    }

    private function decisionPayload(string $kind, int $id, int $reviewer = 1, bool $approve = true): array
    {
        return ['operation' => $kind.'_decision', 'id' => $id, 'approve' => $approve,
            'actor_id' => $this->fixture['users'][$reviewer], 'data' => self::REASON];
    }

    private function assertStored(MaintenanceDocumentVersion $doc, string $bytes): void
    {
        $file = $doc->fresh()->file;
        $this->assertNotNull($file);
        $this->assertSame($bytes, Storage::disk(MaintenanceDocumentFile::DISK)->get($file->storage_key));
        $this->assertSame(hash('sha256', $bytes), $file->sha256);
        $this->assertSame(strlen($bytes), $file->size_bytes);
        $this->assertSame('uploaded', $file->events()->sole()->event);
    }

    private function physicalFiles(): array
    {
        return Storage::disk(MaintenanceDocumentFile::DISK)->allFiles('files');
    }

    public function test_identical_concurrent_uploads_create_one_file_and_one_audit(): void
    {
        $doc = $this->submit()['row'];
        $payload = $this->uploadPayload($doc);
        $results = $this->race([$payload, $payload]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertStored($doc, self::PDF);
        $this->assertCount(1, $this->physicalFiles());
        $this->assertNull($doc->fresh()->decision);
    }

    public function test_different_concurrent_uploads_do_not_overwrite_winner(): void
    {
        $doc = $this->submit()['row'];
        $other = str_replace('Catalog', 'Pages', self::PDF);
        $results = $this->race([$this->uploadPayload($doc), $this->uploadPayload($doc, $other)]);
        $this->statuses($results, [201, 409]);
        $this->assertStored($doc, $results[0]['status'] === 201 ? self::PDF : $other);
        $this->assertCount(1, $this->physicalFiles());
    }

    public function test_upload_and_approval_race_never_approves_without_committed_file(): void
    {
        $doc = $this->submit()['row'];
        $results = $this->race([$this->uploadPayload($doc), $this->decisionPayload('evidence', $doc->id)]);
        $this->assertSame(201, $results[0]['status']);
        $this->assertContains($results[1]['status'], [201, 409], json_encode($results));
        $this->assertStored($doc, self::PDF);
        if ($results[1]['status'] === 409) {
            $this->assertNull($doc->fresh()->decision);
            $this->decide($doc);
        }
        $this->assertSame('approved', $doc->fresh()->decision->decision);
        $this->assertCount(1, $this->physicalFiles());
    }

    public function test_upload_and_rejection_race_preserves_final_decision_and_never_orphans_file(): void
    {
        $doc = $this->submit()['row'];
        $results = $this->race([$this->uploadPayload($doc), $this->decisionPayload('evidence', $doc->id, approve: false)]);
        $this->assertSame(201, $results[1]['status']);
        $this->assertContains($results[0]['status'], [201, 409], json_encode($results));
        $this->assertSame('rejected', $doc->fresh()->decision->decision);
        if ($results[0]['status'] === 201) {
            $this->assertStored($doc, self::PDF);
            $this->assertCount(1, $this->physicalFiles());
        } else {
            $this->assertNull($doc->fresh()->file);
            $this->assertSame([], $this->physicalFiles());
        }
    }

    public function test_competing_rule_approvals_same_effective_date_have_one_winner(): void
    {
        $action = app(ManageDocumentRules::class);
        $one = $action->propose($this->fixture['profile'], 'kir', $this->ruleData(), $this->actor())['row'];
        $two = $action->propose($this->fixture['profile'], 'kir', $this->ruleData(), $this->actor())['row'];
        $results = $this->race([$this->decisionPayload('rule', $one->id), $this->decisionPayload('rule', $two->id, 2)]);
        $this->statuses($results, [201, 409]);
        $decision = DB::table('maintenance_document_rule_decisions')->where('requirement_id', $this->fixture['requirement'])->sole();
        $this->assertSame('approved', $decision->decision);
        $this->assertSame((int) ($results[0]['status'] === 201 ? $one->id : $two->id), (int) $decision->rule_version_id);
    }

    public function test_competing_renewal_approvals_cannot_fork_accepted_lineage(): void
    {
        $first = $this->accepted();
        $one = $this->submit($this->next($first))['row'];
        $two = $this->submit($this->next($first, ['valid_from' => '2027-07-01']))['row'];
        $this->upload($one);
        $this->upload($two);
        $results = $this->race([$this->decisionPayload('evidence', $one->id), $this->decisionPayload('evidence', $two->id, 2)]);
        $this->statuses($results, [201, 409]);
        $this->assertSame(2, DB::table('maintenance_document_decisions')->where('requirement_id', $this->fixture['requirement'])->where('decision', 'approved')->count());
        $winner = $results[0]['status'] === 201 ? $one : $two;
        $loser = $results[0]['status'] === 201 ? $two : $one;
        $this->assertSame('approved', $winner->fresh()->decision->decision);
        $this->assertNull($loser->fresh()->decision);
        $this->assertCount(3, $this->physicalFiles());
    }

    public function test_competing_same_day_checks_cannot_both_set_baseline(): void
    {
        $rule = $this->requiredRule();
        $one = $this->inspect($this->observation($rule))['row'];
        $two = $this->inspect($this->observation($rule, ['result' => 'unable_to_verify']))['row'];
        $results = $this->race([$this->decisionPayload('check', $one->id), $this->decisionPayload('check', $two->id, 2)]);
        $this->statuses($results, [201, 409]);
        $row = $this->monitor('2027-02-10 09:00:00');
        $winner = $results[0]['status'] === 201 ? $one : $two;
        $this->assertSame($winner->id, $row['check_id']);
        $this->assertSame($winner->result, $row['check_result']);
        $this->assertSame(1, DB::table('maintenance_document_check_decisions')->where('requirement_id', $this->fixture['requirement'])->count());
    }

    public function test_concurrent_identical_submission_and_decision_replay(): void
    {
        $payload = ['operation' => 'evidence_submit', 'id' => $this->fixture['requirement'], 'data' => $this->data()];
        $results = $this->race([$payload, $payload]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $doc = MaintenanceDocumentVersion::query()->findOrFail($results[0]['id']);
        $this->upload($doc);
        $decision = $this->decisionPayload('evidence', $doc->id);
        $results = $this->race([$decision, $decision]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertSame(1, DB::table('maintenance_document_versions')->where('requirement_id', $this->fixture['requirement'])->count());
        $this->assertSame(1, DB::table('maintenance_document_decisions')->where('requirement_id', $this->fixture['requirement'])->count());
        $this->assertStored($doc, self::PDF);
    }
}
