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
        Schema::table('maintenance_document_rule_versions', function (Blueprint $table): void {
            $table->unique(['requirement_id', 'id'], 'md_rule_check_identity_uq');
        });

        Schema::create('maintenance_document_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requirement_id')->constrained('maintenance_document_requirements', indexName: 'md_check_req_fk')->restrictOnDelete();
            $table->unsignedBigInteger('rule_version_id');
            // Null is allowed when the inspection finds no available document.
            $table->unsignedBigInteger('document_version_id')->nullable();
            $table->date('check_date');
            $table->string('result', 24);
            $table->text('evidence_reference');
            $table->text('notes');
            $table->foreignId('checked_by')->constrained('users', indexName: 'md_check_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['requirement_id', 'id', 'checked_by'], 'md_check_identity_uq');
            $table->foreign(['requirement_id', 'rule_version_id'], 'md_check_rule_fk')
                ->references(['requirement_id', 'id'])->on('maintenance_document_rule_versions')->restrictOnDelete();
            $table->foreign(['requirement_id', 'document_version_id'], 'md_check_doc_fk')
                ->references(['requirement_id', 'id'])->on('maintenance_document_versions')->restrictOnDelete();
            $table->index(['requirement_id', 'check_date', 'id'], 'md_check_history_idx');
        });

        Schema::create('maintenance_document_check_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('requirement_id');
            $table->unsignedBigInteger('check_id');
            $table->unsignedBigInteger('checked_by');
            $table->string('decision', 12);
            $table->foreignId('decided_by')->constrained('users', indexName: 'md_check_dec_actor_fk')->restrictOnDelete();
            $table->dateTime('decided_at');
            $table->text('reason');
            $table->foreign(['requirement_id', 'check_id', 'checked_by'], 'md_check_dec_check_fk')
                ->references(['requirement_id', 'id', 'checked_by'])->on('maintenance_document_checks')->restrictOnDelete();
            $table->unique('check_id', 'md_check_dec_once_uq');
            $table->index(['requirement_id', 'decision', 'id'], 'md_check_dec_history_idx');
        });

        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_checks ADD CONSTRAINT md_check_result_chk CHECK (
            result IN ('satisfactory', 'issues_found', 'unable_to_verify')
            AND (result <> 'satisfactory' OR document_version_id IS NOT NULL)
            AND LENGTH(TRIM(evidence_reference)) > 0 AND LENGTH(TRIM(notes)) > 0
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_check_decisions ADD CONSTRAINT md_check_dec_chk CHECK (
            decision IN ('approved', 'rejected') AND decided_by <> checked_by AND LENGTH(TRIM(reason)) > 0
        )");
    }

    public function down(): void
    {
        foreach (['maintenance_document_check_decisions', 'maintenance_document_checks'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori pemeriksaan dokumen sudah tersedia.');
            }
        }

        Schema::dropIfExists('maintenance_document_check_decisions');
        Schema::dropIfExists('maintenance_document_checks');
        Schema::table('maintenance_document_rule_versions', function (Blueprint $table): void {
            $table->dropUnique('md_rule_check_identity_uq');
        });
    }
};
