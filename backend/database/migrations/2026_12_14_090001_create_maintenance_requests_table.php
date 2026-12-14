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
        // Immutable intake only. Review will resolve authoritative asset,
        // owner and priority in a separate workflow; no client-set status.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $collation = $sqlite ? 'BINARY' : 'utf8mb4_bin';
        Schema::create('maintenance_requests', function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->string('request_no', 80)->unique('maint_req_no_uq');
            $table->string('source_system', 24)->collation($collation);
            $table->string('external_namespace', 80)->collation($collation)->nullable();
            $table->string('external_ref', 191)->collation($collation)->nullable();
            $table->foreignId('requester_id')->nullable()->constrained('users', indexName: 'maint_req_requester_fk')->restrictOnDelete();
            $table->text('reported_requester')->nullable();
            $table->foreignId('reported_asset_id')->nullable()->constrained('maintenance_assets', indexName: 'maint_req_asset_fk')->restrictOnDelete();
            $table->foreignId('reported_company_id')->nullable()->constrained('companies', indexName: 'maint_req_company_fk')->restrictOnDelete();
            $table->text('reported_asset_text')->nullable();
            $table->text('description');
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('recorded_by')->constrained('users', indexName: 'maint_req_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->uuid('idempotency_key')->unique('maint_req_idem_uq');
            $table->char('fingerprint', 64);
            $table->unique(['source_system', 'external_namespace', 'external_ref'], 'maint_req_external_uq');
            $table->index(['requester_id', 'id'], 'maint_req_requester_history_idx');
            $table->index(['reported_company_id', 'id'], 'maint_req_company_history_idx');
            $table->index(['reported_asset_id', 'id'], 'maint_req_asset_history_idx');
        });

        // Keep the same checks on SQLite used by the in-memory seeder tests.
        $check = static function (string $sql) use ($sqlite): void {
            DB::statement($sqlite ? str_replace('CHAR_LENGTH(', 'LENGTH(', $sql) : $sql);
        };

        $check("ALTER TABLE maintenance_requests ADD CONSTRAINT maint_req_source_chk CHECK (
            source_system IN ('local', 'smart_salary')
            AND (source_system <> 'local' OR (requester_id IS NOT NULL AND external_namespace IS NULL AND external_ref IS NULL))
            AND (source_system <> 'smart_salary' OR (reported_requester IS NOT NULL AND CHAR_LENGTH(TRIM(reported_requester)) > 0))
        )");
        // NULL references remain distinct; no guessed deduplication of
        // text-only reports. Exact source namespace/reference when present.
        $check('ALTER TABLE maintenance_requests ADD CONSTRAINT maint_req_external_chk CHECK (
            (external_namespace IS NULL AND external_ref IS NULL)
            OR (external_namespace IS NOT NULL AND external_ref IS NOT NULL
                AND CHAR_LENGTH(TRIM(external_namespace)) > 0 AND CHAR_LENGTH(TRIM(external_ref)) > 0
                AND CHAR_LENGTH(TRIM(external_namespace)) = CHAR_LENGTH(external_namespace)
                AND CHAR_LENGTH(TRIM(external_ref)) = CHAR_LENGTH(external_ref))
        )');
        $check('ALTER TABLE maintenance_requests ADD CONSTRAINT maint_req_reported_asset_chk CHECK (
            (reported_asset_id IS NOT NULL AND reported_company_id IS NOT NULL)
            OR (reported_asset_id IS NULL AND reported_asset_text IS NOT NULL AND CHAR_LENGTH(TRIM(reported_asset_text)) > 0)
        )');
        $check('ALTER TABLE maintenance_requests ADD CONSTRAINT maint_req_content_chk CHECK (
            CHAR_LENGTH(TRIM(request_no)) > 0 AND CHAR_LENGTH(TRIM(description)) > 0
            AND CHAR_LENGTH(fingerprint) = 64
        )');
    }

    public function down(): void
    {
        if (DB::table('maintenance_requests')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori pengajuan maintenance sudah tersedia.');
        }

        Schema::dropIfExists('maintenance_requests');
    }
};
