<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_document_checks', function (Blueprint $table): void {
            // Existing historical proposals keep null; new Actions always supply both.
            $table->uuid('idempotency_key')->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->unique('idempotency_key', 'md_check_idempotency_uq');
        });
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_document_checks ADD CONSTRAINT md_check_idempotency_chk CHECK (
            (idempotency_key IS NULL AND fingerprint IS NULL)
            OR (idempotency_key IS NOT NULL AND fingerprint IS NOT NULL
                AND LENGTH(idempotency_key) = 36 AND LENGTH(fingerprint) = 64)
        )');
    }

    public function down(): void
    {
        if (DB::table('maintenance_document_checks')->whereNotNull('idempotency_key')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori idempotency pemeriksaan dokumen telah digunakan.');
        }
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS md_check_idempotency_chk_insert');
            DB::statement('DROP TRIGGER IF EXISTS md_check_idempotency_chk_update');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE maintenance_document_checks DROP CHECK md_check_idempotency_chk');
        } else {
            DB::statement('ALTER TABLE maintenance_document_checks DROP CONSTRAINT md_check_idempotency_chk');
        }
        Schema::table('maintenance_document_checks', function (Blueprint $table): void {
            $table->dropUnique('md_check_idempotency_uq');
            $table->dropColumn(['idempotency_key', 'fingerprint']);
        });
    }
};
