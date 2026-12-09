<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class ImmediateDocumentKeyMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.document_key_migration' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('document_key_migration');
        foreach (['goods_receipts', 'distributions'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('status');
            });
        }
        DB::table('goods_receipts')->insert(['id' => 1, 'status' => 'pending']);
        DB::table('distributions')->insert(['id' => 1, 'status' => 'preparing']);
    }

    protected function tearDown(): void
    {
        DB::purge('document_key_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_28_120001_add_immediate_document_creation_keys.php');
    }

    public function test_migration_retry_preserves_legacy_rows_without_processing_them(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame('pending', DB::table('goods_receipts')->sole()->status);
        $this->assertSame('preparing', DB::table('distributions')->sole()->status);
        $this->assertNull(DB::table('goods_receipts')->sole()->creation_key);
        $this->assertNull(DB::table('distributions')->sole()->creation_fingerprint);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('goods_receipts', 'creation_key'));
        $this->assertFalse(Schema::hasColumn('distributions', 'creation_fingerprint'));
        $this->assertSame('pending', DB::table('goods_receipts')->sole()->status);
        $this->assertSame('preparing', DB::table('distributions')->sole()->status);
    }

    public function test_rollback_refuses_to_remove_a_used_retry_key(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('distributions')->where('id', 1)->update([
            'creation_key' => 'c3286df7-5a51-43ac-8c9d-a9693baa2800', 'creation_fingerprint' => str_repeat('a', 64),
        ]);
        try {
            $migration->down();
            $this->fail('Kunci retry yang telah digunakan harus dipertahankan.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('goods_receipts', 'creation_key'));
        $this->assertSame('c3286df7-5a51-43ac-8c9d-a9693baa2800', DB::table('distributions')->sole()->creation_key);
    }
}
