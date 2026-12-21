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
        // Composite FK target ensures that a cycle cannot reference another plan's version.
        Schema::table('maintenance_plan_versions', function (Blueprint $table): void {
            $table->unique(['plan_id', 'id'], 'maint_plan_ver_identity_uq');
        });

        Schema::create('maintenance_service_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('maintenance_plans', indexName: 'maint_srv_plan_fk')->restrictOnDelete();
            // Actual local service/commissioning date; no invented clock time for legacy evidence.
            $table->date('service_date');
            $table->string('source', 24);
            $table->foreignId('odometer_reading_id')->nullable()->constrained('maintenance_meter_readings', indexName: 'maint_srv_km_read_fk')->restrictOnDelete();
            $table->decimal('odometer_km', 18, 3)->nullable();
            $table->foreignId('hourmeter_reading_id')->nullable()->constrained('maintenance_meter_readings', indexName: 'maint_srv_hr_read_fk')->restrictOnDelete();
            $table->decimal('hourmeter_hours', 18, 3)->nullable();
            $table->text('evidence_reference');
            $table->text('notes');
            $table->foreignId('recorded_by')->constrained('users', indexName: 'maint_srv_record_fk')->restrictOnDelete();
            $table->foreignId('verified_by')->constrained('users', indexName: 'maint_srv_verify_fk')->restrictOnDelete();
            $table->dateTime('verified_at');
            $table->dateTime('created_at');
            $table->unique(['plan_id', 'id'], 'maint_srv_identity_uq');
            $table->index(['plan_id', 'service_date', 'id'], 'maint_srv_date_idx');
        });

        Schema::create('maintenance_service_cycles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('maintenance_plans', indexName: 'maint_cycle_plan_fk')->restrictOnDelete();
            $table->unsignedBigInteger('plan_version_id');
            $table->unsignedBigInteger('baseline_service_id');
            // Exactly one open row per plan: 1 for open, NULL for every closed row.
            // A CHECK couples this nullable uniqueness slot to closure evidence.
            $table->unsignedTinyInteger('open_slot')->nullable()->default(1);
            $table->unsignedBigInteger('closing_service_id')->nullable();
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            $table->foreign(['plan_id', 'plan_version_id'], 'maint_cycle_version_fk')
                ->references(['plan_id', 'id'])->on('maintenance_plan_versions')->restrictOnDelete();
            $table->foreign(['plan_id', 'baseline_service_id'], 'maint_cycle_baseline_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_records')->restrictOnDelete();
            $table->foreign(['plan_id', 'closing_service_id'], 'maint_cycle_close_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_records')->restrictOnDelete();
            $table->unique(['plan_id', 'open_slot'], 'maint_cycle_open_uq');
            $table->unique('baseline_service_id', 'maint_cycle_baseline_uq');
            $table->unique('closing_service_id', 'maint_cycle_close_uq');
            $table->index(['plan_id', 'opened_at', 'id'], 'maint_cycle_history_idx');
        });

        // Row-local checks only. Cross-row chronology, correct meter/profile/type,
        // independent verification, authorization and actual qualifying service
        // must be enforced by the subsequent dedicated Actions.
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_service_records ADD CONSTRAINT maint_srv_source_chk CHECK (source IN ('historical_service', 'commissioning', 'verified_service'))");
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_records ADD CONSTRAINT maint_srv_evidence_chk CHECK (LENGTH(TRIM(evidence_reference)) > 0 AND LENGTH(TRIM(notes)) > 0)');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_records ADD CONSTRAINT maint_srv_meter_chk CHECK (
            (odometer_km IS NULL OR odometer_km >= 0)
            AND (hourmeter_hours IS NULL OR hourmeter_hours >= 0)
            AND (odometer_reading_id IS NULL OR odometer_km IS NOT NULL)
            AND (hourmeter_reading_id IS NULL OR hourmeter_hours IS NOT NULL)
        )');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_records ADD CONSTRAINT maint_srv_verify_time_chk CHECK (verified_at <= created_at)');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_cycles ADD CONSTRAINT maint_cycle_state_chk CHECK (
            (open_slot IS NOT NULL AND open_slot = 1 AND closing_service_id IS NULL AND closed_at IS NULL)
            OR (open_slot IS NULL AND closing_service_id IS NOT NULL AND closed_at IS NOT NULL
                AND closing_service_id <> baseline_service_id AND closed_at >= opened_at)
        )');
    }

    public function down(): void
    {
        // MySQL DDL is not atomic. Refuse before dropping anything.
        foreach (['maintenance_service_cycles', 'maintenance_service_records'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori siklus atau servis sudah tersedia.');
            }
        }

        Schema::dropIfExists('maintenance_service_cycles');
        Schema::dropIfExists('maintenance_service_records');
        Schema::table('maintenance_plan_versions', function (Blueprint $table): void {
            $table->dropUnique('maint_plan_ver_identity_uq');
        });
    }
};
