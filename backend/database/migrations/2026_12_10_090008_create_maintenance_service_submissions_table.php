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
        Schema::table('maintenance_service_cycles', function (Blueprint $table): void {
            $table->unique(['plan_id', 'id'], 'maint_cycle_identity_uq');
        });

        Schema::create('maintenance_service_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('maintenance_plans', indexName: 'maint_sub_plan_fk')->restrictOnDelete();
            $table->unsignedBigInteger('expected_version_id');
            $table->unsignedBigInteger('expected_cycle_id')->nullable();
            $table->date('service_date');
            $table->string('source', 24);
            $table->foreignId('odometer_reading_id')->nullable()->constrained('maintenance_meter_readings', indexName: 'maint_sub_km_fk')->restrictOnDelete();
            $table->decimal('odometer_km', 18, 3)->nullable();
            $table->foreignId('hourmeter_reading_id')->nullable()->constrained('maintenance_meter_readings', indexName: 'maint_sub_hr_fk')->restrictOnDelete();
            $table->decimal('hourmeter_hours', 18, 3)->nullable();
            $table->text('evidence_reference');
            $table->text('notes');
            $table->foreignId('submitted_by')->constrained('users', indexName: 'maint_sub_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->uuid('idempotency_key');
            $table->char('fingerprint', 64);
            $table->foreign(['plan_id', 'expected_version_id'], 'maint_sub_version_fk')
                ->references(['plan_id', 'id'])->on('maintenance_plan_versions')->restrictOnDelete();
            $table->foreign(['plan_id', 'expected_cycle_id'], 'maint_sub_cycle_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_cycles')->restrictOnDelete();
            $table->unique('idempotency_key', 'maint_sub_idem_uq');
            $table->index(['plan_id', 'id'], 'maint_sub_history_idx');
        });

        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_service_submissions ADD CONSTRAINT maint_sub_source_chk CHECK (source IN ('historical_service', 'commissioning', 'verified_service'))");
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_submissions ADD CONSTRAINT maint_sub_evidence_chk CHECK (LENGTH(TRIM(evidence_reference)) > 0 AND LENGTH(TRIM(notes)) > 0)');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_submissions ADD CONSTRAINT maint_sub_meter_chk CHECK (
            (odometer_km IS NULL OR odometer_km >= 0)
            AND (hourmeter_hours IS NULL OR hourmeter_hours >= 0)
            AND (odometer_reading_id IS NULL OR odometer_km IS NOT NULL)
            AND (hourmeter_reading_id IS NULL OR hourmeter_hours IS NOT NULL)
        )');
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_service_submissions ADD CONSTRAINT maint_sub_initial_chk CHECK (expected_cycle_id IS NULL OR source = 'verified_service')");
    }

    public function down(): void
    {
        if (DB::table('maintenance_service_submissions')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori pengajuan bukti servis sudah tersedia.');
        }

        Schema::dropIfExists('maintenance_service_submissions');
        Schema::table('maintenance_service_cycles', function (Blueprint $table): void {
            $table->dropUnique('maint_cycle_identity_uq');
        });
    }
};
