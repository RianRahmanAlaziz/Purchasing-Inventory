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
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $collation = $sqlite ? 'BINARY' : 'utf8mb4_bin';
        Schema::create('maintenance_request_transitions', function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->foreignId('request_id')->constrained('maintenance_requests', indexName: 'maint_rt_req_fk')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->string('from_status', 32)->collation($collation);
            $table->string('to_status', 32)->collation($collation);
            $table->foreignId('reviewed_asset_id')->nullable()->constrained('maintenance_assets', indexName: 'maint_rt_asset_fk')->restrictOnDelete();
            $table->foreignId('reviewed_company_id')->nullable()->constrained('companies', indexName: 'maint_rt_company_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName: 'maint_rt_actor_fk')->restrictOnDelete();
            $table->text('reason');
            $table->text('resolution_note')->nullable();
            $table->dateTime('created_at');
            $table->uuid('idempotency_key')->unique('maint_rt_idem_uq');
            $table->char('fingerprint', 64);
            $table->unique(['request_id', 'sequence_no'], 'maint_rt_sequence_uq');
        });

        $check = static function (string $sql) use ($sqlite): void {
            DB::statement($sqlite ? str_replace('CHAR_LENGTH(', 'LENGTH(', $sql) : $sql);
        };
        $check("ALTER TABLE maintenance_request_transitions ADD CONSTRAINT maint_rt_path_chk CHECK (
            (sequence_no = 1 AND from_status = 'requested' AND to_status = 'reviewed')
            OR (sequence_no = 2 AND from_status = 'reviewed' AND to_status IN ('approved', 'rejected'))
            OR (sequence_no = 3 AND from_status = 'approved' AND to_status = 'closed_without_wo')
        )");
        $check("ALTER TABLE maintenance_request_transitions ADD CONSTRAINT maint_rt_scope_chk CHECK (
            (to_status = 'reviewed' AND reviewed_asset_id IS NOT NULL AND reviewed_company_id IS NOT NULL)
            OR (to_status <> 'reviewed' AND reviewed_asset_id IS NULL AND reviewed_company_id IS NULL)
        )");
        $check("ALTER TABLE maintenance_request_transitions ADD CONSTRAINT maint_rt_content_chk CHECK (
            CHAR_LENGTH(TRIM(reason)) > 0 AND CHAR_LENGTH(fingerprint) = 64
            AND ((to_status = 'closed_without_wo' AND resolution_note IS NOT NULL AND CHAR_LENGTH(TRIM(resolution_note)) > 0)
                OR (to_status <> 'closed_without_wo' AND resolution_note IS NULL))
        )");
    }

    public function down(): void
    {
        if (DB::table('maintenance_request_transitions')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori transisi maintenance request sudah tersedia.');
        }

        Schema::dropIfExists('maintenance_request_transitions');
    }
};
