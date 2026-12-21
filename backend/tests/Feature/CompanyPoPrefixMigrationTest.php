<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class CompanyPoPrefixMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.company_po_prefix_migration' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('company_po_prefix_migration');
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('po_number')->unique();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('status');
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'PT Lama', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
        DB::table('purchase_orders')->insert([
            ['id' => 1, 'po_number' => 'PO-000001', 'company_id' => 1, 'status' => 'approved', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00'],
            ['id' => 2, 'po_number' => 'PO-OLD-ULID', 'company_id' => null, 'status' => 'draft', 'created_at' => '2026-11-02 00:00:00', 'updated_at' => '2026-11-02 00:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('company_po_prefix_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_130001_add_company_po_prefixes.php');
    }

    private function snapshot(): array
    {
        return [DB::table('companies')->get(['id', 'name', 'created_at', 'updated_at'])->map(static fn (object $row): array => (array) $row)->all(),
            DB::table('purchase_orders')->orderBy('id')->get(['id', 'po_number', 'company_id', 'status', 'created_at', 'updated_at'])->map(static fn (object $row): array => (array) $row)->all()];
    }

    public function test_company_sequences_seed_historical_maxima_without_renumbering(): void
    {
        DB::table('purchase_orders')->insert([
            ['id' => 3, 'po_number' => 'SMT-000096', 'company_id' => 1, 'status' => 'approved'],
            ['id' => 4, 'po_number' => 'IR-000095-1', 'company_id' => 2, 'status' => 'cancelled'],
            ['id' => 5, 'po_number' => 'KTR-000088', 'company_id' => 3, 'status' => 'draft'],
        ]);
        $before = $this->snapshot();
        $migration = require database_path('migrations/2026_12_21_090001_create_purchase_order_number_sequences.php');
        $migration->up();
        $migration->up();

        $this->assertSame($before, $this->snapshot());
        $sequences = DB::table('purchase_order_number_sequences')->pluck('last_number', 'scope_key');
        $this->assertSame(96, (int) $sequences['company:1']);
        $this->assertSame(95, (int) $sequences['company:2']);
        $this->assertSame(88, (int) $sequences['company:3']);
        $this->assertSame(95, (int) $sequences['prefix:IR']);
        $this->assertSame(1, (int) $sequences['prefix:PO']);
    }

    public function test_repeatable_expansion_keeps_all_legacy_numbers_and_allows_old_writers(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame($before, $this->snapshot());
        $this->assertNull(DB::table('companies')->sole()->po_prefix);
        $this->assertSame(2, DB::table('purchase_orders')->whereNull('po_number_prefix')->count());
        DB::table('purchase_orders')->insert(['id' => 3, 'po_number' => 'PO-OLD-WRITER', 'status' => 'draft']);
        $this->assertNull(DB::table('purchase_orders')->where('id', 3)->value('po_number_prefix'));
        $this->assertTrue(Schema::hasIndex('companies', 'companies_po_prefix_unique'));
    }

    public function test_unused_columns_can_roll_back_without_altering_old_rows(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('companies', 'po_prefix'));
        $this->assertFalse(Schema::hasColumn('purchase_orders', 'po_number_prefix'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rollback_checks_both_tables_before_dropping_a_configured_company_code(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('companies')->where('id', 1)->update(['po_prefix' => 'SMT']);
        try {
            $migration->down();
            $this->fail('Kode PT yang sudah disimpan harus dipertahankan.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'po_number_prefix'));
        $this->assertSame('SMT', DB::table('companies')->where('id', 1)->value('po_prefix'));
    }

    public function test_rollback_keeps_the_numbering_snapshot_of_new_documents(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('purchase_orders')->where('id', 2)->update(['po_number_prefix' => 'PO']);
        try {
            $migration->down();
            $this->fail('Snapshot nomor PO baru harus dipertahankan.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('companies', 'po_prefix'));
        $this->assertSame('PO', DB::table('purchase_orders')->where('id', 2)->value('po_number_prefix'));
    }

    public function test_partially_expanded_schema_resumes_without_renumbering_documents(): void
    {
        $before = $this->snapshot();
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('po_prefix', 8)->nullable();
        });
        $this->migration()->up();
        $this->assertTrue(Schema::hasIndex('companies', 'companies_po_prefix_unique'));
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'po_number_prefix'));
        $this->assertSame($before, $this->snapshot());
    }
}
