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
        Schema::create('maintenance_document_files', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('requirement_id');
            $table->unsignedBigInteger('document_version_id');
            // Server-generated relative storage key; no client path or public URL.
            $table->string('storage_key', 100);
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users', indexName: 'md_file_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->foreign(['requirement_id', 'document_version_id'], 'md_file_ver_fk')
                ->references(['requirement_id', 'id'])->on('maintenance_document_versions')->restrictOnDelete();
            $table->unique('document_version_id', 'md_file_ver_uq');
            $table->unique('storage_key', 'md_file_key_uq');
        });

        Schema::create('maintenance_document_file_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('file_id')->constrained('maintenance_document_files', indexName: 'md_file_event_file_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName: 'md_file_event_actor_fk')->restrictOnDelete();
            $table->string('event', 24);
            $table->unsignedTinyInteger('upload_slot')->nullable();
            $table->string('reason_code', 80);
            $table->dateTime('created_at');
            $table->unique(['file_id', 'upload_slot'], 'md_file_event_upload_uq');
            $table->index(['file_id', 'id'], 'md_file_event_history_idx');
        });

        // SQLite in-memory seeder tests exercise the same migration. Keep
        // checksum validation on both engines, without MySQL-only functions
        // on SQLite. Byte length also rejects embedded NUL/non-ASCII input.
        $checksumCheck = DB::connection()->getDriverName() === 'sqlite'
            ? "LENGTH(sha256) = 64 AND LENGTH(HEX(sha256)) = 128 AND sha256 NOT GLOB '*[^0-9a-fA-F]*'"
            : 'CHAR_LENGTH(sha256) = 64 AND UNHEX(sha256) IS NOT NULL';

        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_files ADD CONSTRAINT md_file_meta_chk CHECK (
            mime_type IN ('application/pdf', 'image/jpeg', 'image/png')
            AND size_bytes BETWEEN 1 AND 10485760
            AND LENGTH(TRIM(storage_key)) > 0
            AND ({$checksumCheck})
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_file_events ADD CONSTRAINT md_file_event_chk CHECK (
            ((event = 'uploaded' AND upload_slot IS NOT NULL AND upload_slot = 1)
                OR (event IN ('download_authorized', 'download_failed') AND upload_slot IS NULL))
            AND LENGTH(TRIM(reason_code)) > 0
        )");
    }

    public function down(): void
    {
        foreach (['maintenance_document_file_events', 'maintenance_document_files'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori file dokumen sudah tersedia.');
            }
        }
        Schema::dropIfExists('maintenance_document_file_events');
        Schema::dropIfExists('maintenance_document_files');
    }
};
