<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class DistributionTransactionNumberMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.distribution_transaction_migration' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('distribution_transaction_migration');
        Schema::create('distributions', function (Blueprint $table): void {
            $table->id();
            $table->string('distribution_number')->unique();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('status');
            $table->text('purpose');
            $table->timestamps();
        });
        DB::table('distributions')->insert([
            ['id' => 1, 'distribution_number' => 'DIST-000001', 'company_id' => 1, 'status' => 'completed', 'purpose' => 'Dokumen lama', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00'],
            ['id' => 2, 'distribution_number' => 'DIST-LEGACY', 'company_id' => null, 'status' => 'preparing', 'purpose' => 'Belum dikirim', 'created_at' => '2026-11-02 00:00:00', 'updated_at' => '2026-11-02 00:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('distribution_transaction_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_120001_add_transaction_number_to_distributions.php');
    }

    private function snapshot(): array
    {
        return DB::table('distributions')->orderBy('id')->get(['id', 'distribution_number', 'company_id', 'status', 'purpose', 'created_at', 'updated_at'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    public function test_expansion_is_repeatable_preserves_all_legacy_values_and_accepts_old_writers(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(2, DB::table('distributions')->whereNull('transaction_number')->count());
        DB::table('distributions')->insert(['id' => 3, 'distribution_number' => 'DIST-OLD-WRITER', 'status' => 'completed', 'purpose' => 'Penulisan format lama']);
        $this->assertNull(DB::table('distributions')->where('id', 3)->value('transaction_number'));
    }

    public function test_unused_optional_column_can_roll_back_without_changing_legacy_documents(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('distributions', 'transaction_number'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rollback_refuses_to_discard_a_manual_number_already_entered(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('distributions')->where('id', 1)->update(['transaction_number' => 'SJ/GA/001']);
        $before = $this->snapshot();
        try {
            $migration->down();
            $this->fail('Nomor transaksi yang terisi harus dipertahankan.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(Schema::hasColumn('distributions', 'transaction_number'));
        $this->assertSame('SJ/GA/001', DB::table('distributions')->where('id', 1)->value('transaction_number'));
    }
}
