<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceDocumentFileSqliteSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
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

    private function file(MaintenanceDocumentVersion $doc, array $changes = []): MaintenanceDocumentFile
    {
        return $this->row(MaintenanceDocumentFile::class, array_replace([
            'requirement_id' => $doc->requirement_id, 'document_version_id' => $doc->id,
            'storage_key' => 'files/'.Str::uuid().'.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 1234, 'sha256' => hash('sha256', 'Synthetic fixture'),
            'uploaded_by' => $doc->submitted_by, 'created_at' => '2027-01-15 01:00:00',
        ], $changes));
    }

    public function test_sqlite_checksum_constraint_accepts_hex_and_rejects_invalid_values(): void
    {
        $doc = $this->document($this->requirement());
        foreach ([
            str_repeat('a', 63),
            str_repeat('a', 65),
            str_repeat('z', 64),
            str_repeat('a', 63).' ',
            str_repeat('a', 63)."\0",
            str_repeat('a', 63).'é',
        ] as $invalid) {
            try {
                $this->file($doc, ['sha256' => $invalid]);
                $this->fail('Expected invalid SHA-256 to be rejected by SQLite.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
                $this->assertStringContainsString('md_file_meta_chk', $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('maintenance_document_files', 0);
        $hash = hash('sha256', 'Synthetic SQLite checksum fixture');
        $this->assertSame($hash, $this->file($doc, ['sha256' => $hash])->sha256);
        $other = $this->document($this->requirement());
        $this->assertSame(strtoupper($hash), $this->file($other, ['sha256' => strtoupper($hash)])->sha256);
        $this->assertDatabaseCount('maintenance_document_files', 2);
    }
}
