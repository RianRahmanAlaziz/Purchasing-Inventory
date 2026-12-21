<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Queries\ListDocumentMonitoring;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Synthetic 120-profile report, crosses the 100-profile batch boundary. */
final class MaintenanceDocumentMonitoringPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    public function test_report_query_budget_exact_filtered_total_and_page_across_batches(): void
    {
        $company = Company::query()->create(['name' => 'PT Document Benchmark '.Str::random(12)]);
        $maker = User::factory()->create(['is_active' => true])->id;
        $reviewer = User::factory()->create(['is_active' => true])->id;
        $expired = [];
        $all = [];
        $created = '2026-12-11 01:00:00';
        $decided = '2026-12-11 02:00:00';

        // 120 KIR rules and completed verified checks; 60 expired approved
        // documents, 60 pending candidates, other 360 slots unconfigured.
        // All metadata is synthetic; no physical files are required for this
        // read-only legacy-history fixture.
        for ($i = 1; $i <= 120; $i++) {
            $asset = DB::table('maintenance_assets')->insertGetId([
                'company_id' => $company->id, 'sequence_number' => $i,
                'asset_code' => 'DBENCH-'.Str::upper(Str::random(16)),
                'asset_name' => 'Synthetic monitoring benchmark vehicle',
                'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                'registered_by' => $maker, 'registered_at' => $created, 'is_active' => true,
                'created_at' => $created, 'updated_at' => $created,
            ]);
            $profile = DB::table('maintenance_vehicle_profiles')->insertGetId([
                'asset_id' => $asset, 'meter_mode' => 'odometer_km', 'created_by' => $maker,
                'created_at' => $created, 'updated_at' => $created,
            ]);
            $all[] = $profile;
            $req = DB::table('maintenance_document_requirements')->insertGetId([
                'vehicle_profile_id' => $profile, 'document_type' => 'kir',
                'created_by' => $maker, 'created_at' => $created,
            ]);
            $rule = DB::table('maintenance_document_rule_versions')->insertGetId([
                'requirement_id' => $req, 'effective_from' => '2027-01-01',
                'applicability' => 'required', 'check_interval_months' => 6,
                'check_warning_days' => 14, 'expiry_warning_days' => 30,
                'reason' => 'Synthetic benchmark rule.', 'proposed_by' => $maker, 'created_at' => $created,
            ]);
            DB::table('maintenance_document_rule_decisions')->insert([
                'requirement_id' => $req, 'rule_version_id' => $rule, 'proposed_by' => $maker,
                'effective_from' => '2027-01-01', 'decision' => 'approved', 'approved_slot' => 1,
                'decided_by' => $reviewer, 'decided_at' => $decided, 'reason' => 'Synthetic benchmark review.',
            ]);
            $doc = DB::table('maintenance_document_versions')->insertGetId([
                'requirement_id' => $req, 'change_kind' => 'initial', 'owner_company_id' => $company->id,
                'valid_from' => '2026-12-11', 'expires_on' => '2027-02-01',
                'evidence_reference' => 'Synthetic benchmark reference.', 'notes' => 'Synthetic metadata.',
                'submitted_by' => $maker, 'created_at' => $created,
            ]);
            $hasApproved = $i % 2 === 0;
            if ($hasApproved) {
                $expired[] = $profile;
                DB::table('maintenance_document_decisions')->insert([
                    'requirement_id' => $req, 'document_version_id' => $doc,
                    'submitted_by' => $maker, 'decision' => 'approved', 'decided_by' => $reviewer,
                    'decided_at' => $decided, 'reason' => 'Synthetic benchmark review.',
                ]);
            }
            $check = DB::table('maintenance_document_checks')->insertGetId([
                'requirement_id' => $req, 'rule_version_id' => $rule,
                'document_version_id' => $hasApproved ? $doc : null,
                'check_date' => '2027-01-15', 'result' => 'issues_found',
                'evidence_reference' => 'Synthetic benchmark observation.', 'notes' => 'Synthetic metadata.',
                'checked_by' => $maker, 'created_at' => '2027-01-15 01:00:00',
            ]);
            DB::table('maintenance_document_check_decisions')->insert([
                'requirement_id' => $req, 'check_id' => $check, 'checked_by' => $maker,
                'decision' => 'approved', 'decided_by' => $reviewer, 'decided_at' => '2027-01-15 02:00:00',
                'reason' => 'Synthetic benchmark review.',
            ]);
        }

        $query = app(ListDocumentMonitoring::class);
        $asOf = CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC');
        $base = ['company_id' => $company->id];
        $filtered = $base + ['validity_status' => 'expired', 'check_status' => 'normal', 'page' => 6, 'per_page' => 10];
        $page = $this->measured($query, $filtered, $asOf, 'expired page 6');
        $this->assertSame(60, $page->total());
        $this->assertSame(6, $page->lastPage());
        $this->assertSame(array_map('intval', array_slice($expired, 50, 10)),
            array_map('intval', array_column($page->items(), 'vehicle_profile_id')));
        foreach ($page->items() as $row) {
            $this->assertSame('expired', $row['validity']['status']);
            $this->assertSame('normal', $row['check']['status']);
            $this->assertSame('2027-07-15', $row['check']['target_date']);
        }

        $page = $this->measured($query, $base + ['page' => 48, 'per_page' => 10], $asOf, 'all slots page 48');
        $this->assertSame(480, $page->total());
        $this->assertCount(10, $page->items());
        $this->assertSame(end($all), (int) $page->items()[9]['vehicle_profile_id']);
        $this->assertSame('insurance', $page->items()[9]['document_type']);
        $this->assertSame('requirement_missing', $page->items()[9]['validity']['reason_code']);

        $page = $this->measured($query, $base + ['document_type' => 'kir', 'validity_status' => 'missing',
            'check_status' => 'normal', 'page' => 6, 'per_page' => 10], $asOf, 'pending KIR page 6');
        $this->assertSame(60, $page->total());
        $this->assertCount(10, $page->items());
        foreach ($page->items() as $row) {
            $this->assertSame('document_awaiting_verification', $row['validity']['reason_code']);
            $this->assertNull($row['document_version_id']);
        }
        $this->assertSame(120, DB::table('maintenance_document_requirements')
            ->whereIn('vehicle_profile_id', $all)->count());
    }

    private function measured(ListDocumentMonitoring $query, array $filters, CarbonImmutable $asOf, string $label): \Illuminate\Pagination\LengthAwarePaginator
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $start = hrtime(true);
        try {
            $page = $query->paginate($filters, $asOf);
            $queries = count($connection->getQueryLog());
            $elapsedMs = (hrtime(true) - $start) / 1_000_000;
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        // Up to 9 selects per full batch, plus a small implementation margin.
        // No wall-clock assertion: machine speed varies.
        $this->assertLessThanOrEqual(24, $queries, $label.' exceeded query budget');
        fwrite(STDOUT, sprintf("\nDocument benchmark [%s]: %d queries, %.2f ms, total=%d\n",
            $label, $queries, $elapsedMs, $page->total()));

        return $page;
    }
}
