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
        Schema::create('maintenance_document_requirements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'md_req_profile_fk')->restrictOnDelete();
            $table->string('document_type', 32);
            $table->foreignId('created_by')->constrained('users', indexName: 'md_req_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['vehicle_profile_id', 'document_type'], 'md_req_type_uq');
        });

        // Proposals, not active rules. No rule is effective until independently approved.
        Schema::create('maintenance_document_rule_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requirement_id')->constrained('maintenance_document_requirements', indexName: 'md_rule_req_fk')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('applicability', 16);
            $table->unsignedSmallInteger('check_interval_months');
            $table->unsignedSmallInteger('check_warning_days');
            $table->unsignedSmallInteger('expiry_warning_days');
            $table->text('reason');
            $table->text('evidence_reference')->nullable();
            $table->foreignId('proposed_by')->constrained('users', indexName: 'md_rule_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['requirement_id', 'id', 'proposed_by', 'effective_from'], 'md_rule_identity_uq');
            $table->index(['requirement_id', 'effective_from', 'id'], 'md_rule_history_idx');
        });

        Schema::create('maintenance_document_rule_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('requirement_id');
            $table->unsignedBigInteger('rule_version_id');
            // Denormalized maker and date are constrained to the same proposal.
            $table->unsignedBigInteger('proposed_by');
            $table->date('effective_from');
            $table->string('decision', 12);
            $table->unsignedTinyInteger('approved_slot')->nullable();
            $table->foreignId('decided_by')->constrained('users', indexName: 'md_rule_dec_actor_fk')->restrictOnDelete();
            $table->dateTime('decided_at');
            $table->text('reason');
            $table->foreign(['requirement_id', 'rule_version_id', 'proposed_by', 'effective_from'], 'md_rule_dec_ver_fk')
                ->references(['requirement_id', 'id', 'proposed_by', 'effective_from'])
                ->on('maintenance_document_rule_versions')->restrictOnDelete();
            $table->unique('rule_version_id', 'md_rule_dec_once_uq');
            // Multiple rejected proposals allowed; at most one approval per requirement/date.
            $table->unique(['requirement_id', 'effective_from', 'approved_slot'], 'md_rule_dec_date_uq');
        });

        Schema::create('maintenance_document_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requirement_id')->constrained('maintenance_document_requirements', indexName: 'md_ver_req_fk')->restrictOnDelete();
            $table->unsignedBigInteger('previous_version_id')->nullable();
            $table->string('change_kind', 16);
            // Snapshot of asset owning PT, not a claim about legal title/holder.
            $table->foreignId('owner_company_id')->constrained('companies', indexName: 'md_ver_company_fk')->restrictOnDelete();
            $table->string('document_holder_name', 255)->nullable();
            $table->string('document_number', 160)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('expires_on')->nullable();
            // Date-only values use WIB. Optional exact instants are UTC with source zone.
            $table->dateTime('valid_from_at_utc')->nullable();
            $table->string('valid_from_timezone', 64)->nullable();
            $table->dateTime('expires_at_utc')->nullable();
            $table->string('expiry_timezone', 64)->nullable();
            $table->text('evidence_reference');
            $table->text('notes');
            $table->foreignId('submitted_by')->constrained('users', indexName: 'md_ver_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['requirement_id', 'id'], 'md_ver_identity_uq');
            $table->unique(['requirement_id', 'id', 'submitted_by'], 'md_ver_maker_uq');
            $table->foreign(['requirement_id', 'previous_version_id'], 'md_ver_prev_fk')
                ->references(['requirement_id', 'id'])->on('maintenance_document_versions')->restrictOnDelete();
            $table->index(['requirement_id', 'valid_from', 'id'], 'md_ver_history_idx');
        });

        Schema::create('maintenance_document_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('requirement_id');
            $table->unsignedBigInteger('document_version_id');
            $table->unsignedBigInteger('submitted_by');
            $table->string('decision', 12);
            $table->foreignId('decided_by')->constrained('users', indexName: 'md_dec_actor_fk')->restrictOnDelete();
            $table->dateTime('decided_at');
            $table->text('reason');
            $table->foreign(['requirement_id', 'document_version_id', 'submitted_by'], 'md_dec_ver_fk')
                ->references(['requirement_id', 'id', 'submitted_by'])
                ->on('maintenance_document_versions')->restrictOnDelete();
            $table->unique('document_version_id', 'md_dec_once_uq');
            $table->index(['requirement_id', 'decision', 'id'], 'md_dec_history_idx');
        });

        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_requirements ADD CONSTRAINT md_req_type_chk CHECK (
            document_type IN ('kir', 'stnk_registration', 'stnk_annual', 'insurance')
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_rule_versions ADD CONSTRAINT md_rule_config_chk CHECK (
            applicability IN ('required', 'not_required', 'unknown')
            AND check_interval_months > 0 AND check_warning_days < check_interval_months * 28
            AND LENGTH(TRIM(reason)) > 0
            AND (evidence_reference IS NULL OR LENGTH(TRIM(evidence_reference)) > 0)
            AND (applicability <> 'not_required' OR evidence_reference IS NOT NULL)
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_rule_decisions ADD CONSTRAINT md_rule_dec_chk CHECK (
            decided_by <> proposed_by AND LENGTH(TRIM(reason)) > 0
            AND ((decision = 'approved' AND approved_slot IS NOT NULL AND approved_slot = 1)
                OR (decision = 'rejected' AND approved_slot IS NULL))
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_versions ADD CONSTRAINT md_ver_kind_chk CHECK (
            (change_kind = 'initial' AND previous_version_id IS NULL)
            OR (change_kind IN ('renewal', 'correction') AND previous_version_id IS NOT NULL)
        )");
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_document_versions ADD CONSTRAINT md_ver_date_chk CHECK (
            (valid_from IS NULL OR expires_on IS NULL OR valid_from <= expires_on)
            AND ((valid_from_at_utc IS NULL AND valid_from_timezone IS NULL)
                OR (valid_from IS NOT NULL AND valid_from_at_utc IS NOT NULL AND valid_from_timezone IS NOT NULL
                    AND LENGTH(TRIM(valid_from_timezone)) > 0))
            AND ((expires_at_utc IS NULL AND expiry_timezone IS NULL)
                OR (expires_on IS NOT NULL AND expires_at_utc IS NOT NULL AND expiry_timezone IS NOT NULL
                    AND LENGTH(TRIM(expiry_timezone)) > 0))
            AND (valid_from_at_utc IS NULL OR expires_at_utc IS NULL OR valid_from_at_utc < expires_at_utc)
        )');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_document_versions ADD CONSTRAINT md_ver_text_chk CHECK (
            LENGTH(TRIM(evidence_reference)) > 0 AND LENGTH(TRIM(notes)) > 0
            AND (document_number IS NULL OR LENGTH(TRIM(document_number)) > 0)
            AND (document_holder_name IS NULL OR LENGTH(TRIM(document_holder_name)) > 0)
        )');
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_document_decisions ADD CONSTRAINT md_dec_chk CHECK (
            decision IN ('approved', 'rejected') AND decided_by <> submitted_by AND LENGTH(TRIM(reason)) > 0
        )");
    }

    public function down(): void
    {
        $tables = ['maintenance_document_decisions', 'maintenance_document_versions',
            'maintenance_document_rule_decisions', 'maintenance_document_rule_versions',
            'maintenance_document_requirements'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori dokumen kendaraan sudah tersedia.');
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
