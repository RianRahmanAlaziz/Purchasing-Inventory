<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class ItemImportSourceFingerprintMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.import_fingerprint_migration' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('import_fingerprint_migration');
        Schema::create('item_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('fingerprint', 64);
        });
        DB::table('item_imports')->insert([
            ['id' => 1, 'fingerprint' => str_repeat('a', 64)],
            ['id' => 2, 'fingerprint' => str_repeat('a', 64)],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('import_fingerprint_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_30_120001_add_source_fingerprint_to_item_imports.php');
    }

    public function test_expansion_preserves_old_records_without_guessing_unrecoverable_file_hashes(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame(2, DB::table('item_imports')->count());
        $this->assertSame(2, DB::table('item_imports')->whereNull('source_fingerprint')->count());
        $this->assertSame([str_repeat('a', 64), str_repeat('a', 64)], DB::table('item_imports')->orderBy('id')->pluck('fingerprint')->all());
        $migration->down();
        $this->assertFalse(Schema::hasColumn('item_imports', 'source_fingerprint'));
        $this->assertSame(2, DB::table('item_imports')->count());
    }

    public function test_source_fingerprint_is_unique_across_different_import_records(): void
    {
        $this->migration()->up();
        DB::table('item_imports')->where('id', 1)->update(['source_fingerprint' => str_repeat('b', 64)]);
        $this->expectException(QueryException::class);
        DB::table('item_imports')->where('id', 2)->update(['source_fingerprint' => str_repeat('b', 64)]);
    }

    public function test_rollback_refuses_to_remove_an_already_used_duplicate_protection_key(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('item_imports')->where('id', 1)->update(['source_fingerprint' => str_repeat('b', 64)]);
        try {
            $migration->down();
            $this->fail('Rollback harus mempertahankan identitas berkas impor yang telah digunakan.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('item_imports', 'source_fingerprint'));
        $this->assertSame(str_repeat('b', 64), DB::table('item_imports')->where('id', 1)->value('source_fingerprint'));
    }
}
