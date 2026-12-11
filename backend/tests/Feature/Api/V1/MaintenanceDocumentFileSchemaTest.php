<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceDocumentFileEvent;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceDocumentFileSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function profile(): MaintenanceVehicleProfile
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Document '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'DOC-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Plan';
        $asset->asset_type = 'vehicle';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = true;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = 'odometer_km';
        $profile->created_by = $actor->id;
        $profile->save();

        return $profile;
    }

    private function row(string $class, array $attributes): mixed
    {
        $row = new $class();
        $row->forceFill($attributes)->save();
        return $row->refresh();
    }

    private function requirement(?MaintenanceVehicleProfile $profile = null, string $type = 'kir'): MaintenanceDocumentRequirement
    {
        $profile ??= $this->profile();
        return $this->row(MaintenanceDocumentRequirement::class, [
            'vehicle_profile_id' => $profile->id, 'document_type' => $type,
            'created_by' => $profile->created_by, 'created_at' => '2026-12-11 01:00:00',
        ]);
    }

    private function rule(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentRuleVersion
    {
        return $this->row(MaintenanceDocumentRuleVersion::class, array_replace([
            'requirement_id' => $req->id, 'effective_from' => '2027-01-01', 'applicability' => 'required',
            'check_interval_months' => MaintenanceDocumentRequirement::DEFAULT_CHECK_MONTHS[$req->document_type],
            'check_warning_days' => 14, 'expiry_warning_days' => 30, 'reason' => 'Synthetic rule proposal.',
            'proposed_by' => $req->created_by, 'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function ruleDecision(MaintenanceDocumentRuleVersion $rule, array $changes = []): MaintenanceDocumentRuleDecision
    {
        return $this->row(MaintenanceDocumentRuleDecision::class, array_replace([
            'requirement_id' => $rule->requirement_id, 'rule_version_id' => $rule->id,
            'proposed_by' => $rule->proposed_by, 'effective_from' => $rule->effective_from->toDateString(),
            'decision' => 'approved', 'approved_slot' => 1,
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic independent rule decision.',
        ], $changes));
    }

    private function document(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentVersion
    {
        return $this->row(MaintenanceDocumentVersion::class, array_replace([
            'requirement_id' => $req->id, 'change_kind' => 'initial',
            'owner_company_id' => $req->vehicleProfile->asset->company_id,
            'document_holder_name' => 'Synthetic holder', 'document_number' => 'TEST-001',
            'issued_on' => '2026-12-01', 'valid_from' => '2026-12-01', 'expires_on' => '2027-06-01',
            'evidence_reference' => 'Synthetic reference, not uploaded evidence.',
            'notes' => 'Synthetic document candidate.', 'submitted_by' => $req->created_by,
            'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function decision(MaintenanceDocumentVersion $doc, array $changes = []): MaintenanceDocumentDecision
    {
        return $this->row(MaintenanceDocumentDecision::class, array_replace([
            'requirement_id' => $doc->requirement_id, 'document_version_id' => $doc->id,
            'submitted_by' => $doc->submitted_by, 'decision' => 'approved',
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic document decision.',
        ], $changes));
    }

    private function assertMysqlError(array $codes, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $codes);
        }
    }

    private function file(MaintenanceDocumentVersion $doc, array $changes = []): MaintenanceDocumentFile
    {
        return $this->row(MaintenanceDocumentFile::class, array_replace([
            'requirement_id' => $doc->requirement_id, 'document_version_id' => $doc->id,
            'storage_key' => 'files/'.Str::uuid().'.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 1234, 'sha256' => hash('sha256', 'Synthetic fixture'),
            'uploaded_by' => $doc->submitted_by, 'created_at' => '2027-01-15 01:00:00',
        ], $changes));
    }

    private function event(MaintenanceDocumentFile $file, array $changes = []): MaintenanceDocumentFileEvent
    {
        return $this->row(MaintenanceDocumentFileEvent::class, array_replace([
            'file_id' => $file->id, 'actor_id' => $file->uploaded_by,
            'event' => 'uploaded', 'upload_slot' => 1,
            'reason_code' => 'file_stored', 'created_at' => '2027-01-15 01:00:00',
        ], $changes));
    }

    public function test_schema_guarded_and_no_implicit_file_on_document_approval(): void
    {
        $doc = $this->document($this->requirement());
        $this->decision($doc);
        $this->assertNull($doc->file);
        foreach ([MaintenanceDocumentFile::class, MaintenanceDocumentFileEvent::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
            $this->assertDatabaseCount($model->getTable(), 0);
        }
    }

    public function test_one_primary_file_per_version_and_no_cross_requirement_link(): void
    {
        $doc = $this->document($this->requirement());
        $other = $this->document($this->requirement());
        $file = $this->file($doc);
        $this->assertSame($file->id, $doc->fresh()->file->id);
        $this->assertSame($doc->id, $file->documentVersion->id);
        $this->assertSame($doc->requirement_id, $file->requirement->id);
        $this->assertSame($doc->submitted_by, $file->uploader->id);
        $this->assertMysqlError([1062], fn () => $this->file($doc));
        $this->assertMysqlError([1452], fn () => $this->file($other, ['requirement_id' => $doc->requirement_id]));
        $this->assertMysqlError([1062], fn () => $this->file($other, ['storage_key' => $file->storage_key]));
        $this->assertSame($file->sha256, $this->file($other)->sha256);
    }

    public function test_database_metadata_constraints(): void
    {
        $doc = $this->document($this->requirement());
        foreach ([
            ['mime_type' => 'text/html'], ['size_bytes' => 0], ['size_bytes' => 10485761],
            ['storage_key' => '   '], ['sha256' => str_repeat('z', 64)], ['sha256' => 'abc'],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->file($doc, $invalid));
        }
        $this->assertSame(10485760, $this->file($doc, ['size_bytes' => 10485760])->size_bytes);
    }

    public function test_audit_upload_unique_and_multiple_authorized_accesses(): void
    {
        $file = $this->file($this->document($this->requirement()));
        $upload = $this->event($file);
        $actor = User::factory()->create(['is_active' => true]);
        $one = $this->event($file, ['actor_id' => $actor->id, 'event' => 'download_authorized',
            'upload_slot' => null, 'reason_code' => 'integrity_verified']);
        $two = $this->event($file, ['actor_id' => $actor->id, 'event' => 'download_authorized',
            'upload_slot' => null, 'reason_code' => 'integrity_verified']);
        $failed = $this->event($file, ['actor_id' => $actor->id, 'event' => 'download_failed',
            'upload_slot' => null, 'reason_code' => 'checksum_mismatch']);
        $this->assertSame([$failed->id, $two->id, $one->id, $upload->id], $file->events()->pluck('id')->all());
        $this->assertSame($actor->id, $one->actor->id);
        $this->assertSame($file->id, $one->file->id);
        $this->assertMysqlError([1062], fn () => $this->event($file));
        foreach ([
            ['upload_slot' => null], ['event' => 'download_authorized'], ['event' => 'unknown', 'upload_slot' => null],
            ['event' => 'download_failed', 'upload_slot' => null, 'reason_code' => '   '],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->event($file, $invalid));
        }
    }

    public function test_storage_key_and_checksum_hidden_from_model_serialization(): void
    {
        $doc = $this->document($this->requirement());
        $file = $this->file($doc);
        $this->assertArrayNotHasKey('storage_key', $file->toArray());
        $this->assertArrayNotHasKey('sha256', $file->toArray());
        $nested = $doc->fresh()->load('file')->toArray()['file'];
        $this->assertArrayNotHasKey('storage_key', $nested);
        $this->assertArrayNotHasKey('sha256', $nested);
        $this->assertSame(1234, $nested['size_bytes']);
    }

    public function test_restrictive_foreign_keys_immutable_history_and_rollback(): void
    {
        $doc = $this->document($this->requirement());
        $file = $this->file($doc);
        $event = $this->event($file);
        foreach ([
            ['maintenance_document_versions', $doc->id], ['maintenance_document_files', $file->id],
            ['users', $file->uploaded_by],
        ] as [$table, $id]) {
            $this->assertMysqlError([1451], fn () => DB::table($table)->where('id', $id)->delete());
        }
        foreach ([
            fn () => $file->forceFill(['size_bytes' => 1])->save(), fn () => $file->delete(),
            fn () => $event->forceFill(['reason_code' => 'changed'])->save(), fn () => $event->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected immutable model guard.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('tidak dapat', $exception->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_12_11_090003_create_maintenance_document_file_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_document_files'));
        $this->assertTrue(Schema::hasTable('maintenance_document_file_events'));
        $this->assertSame(1234, $file->fresh()->size_bytes);
    }
}
