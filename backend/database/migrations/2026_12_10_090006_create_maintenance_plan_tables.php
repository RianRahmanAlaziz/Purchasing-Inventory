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
        Schema::create('maintenance_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'maint_plan_profile_fk')->restrictOnDelete();
            // Stable task identity, e.g. routine_service. Labels and rules are versioned.
            $table->string('service_code', 80);
            $table->foreignId('created_by')->constrained('users', indexName: 'maint_plan_actor_fk')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['vehicle_profile_id', 'service_code'], 'maint_plan_service_uq');
        });

        Schema::create('maintenance_plan_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('maintenance_plans', indexName: 'maint_plan_ver_plan_fk')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('service_name', 200);
            // NULL disables a trigger. Combined triggers are OR, never AND.
            $table->decimal('interval_km', 18, 3)->nullable();
            $table->unsignedSmallInteger('interval_months')->nullable();
            $table->decimal('interval_hours', 18, 3)->nullable();
            $table->decimal('warning_km', 18, 3)->nullable();
            $table->unsignedSmallInteger('warning_days')->nullable();
            $table->decimal('warning_hours', 18, 3)->nullable();
            $table->foreignId('published_by')->constrained('users', indexName: 'maint_plan_ver_actor_fk')->restrictOnDelete();
            $table->dateTime('published_at');
            $table->text('reason');
            $table->unique(['plan_id', 'effective_from'], 'maint_plan_ver_date_uq');
        });

        // Row-local invariants. Profile/type, date, authorization and publication
        // chronology belong to the future Action. No default creates a live plan.
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_plans ADD CONSTRAINT maint_plan_code_chk CHECK (LENGTH(TRIM(service_code)) > 0)');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_plan_versions ADD CONSTRAINT maint_plan_trigger_chk CHECK (
            (interval_km IS NOT NULL OR interval_months IS NOT NULL OR interval_hours IS NOT NULL)
            AND (interval_km IS NULL OR (interval_km > 0 AND interval_km <= 10000))
            AND (interval_months IS NULL OR interval_months > 0)
            AND (interval_hours IS NULL OR interval_hours > 0)
        )');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_plan_versions ADD CONSTRAINT maint_plan_warning_chk CHECK (
            (warning_km IS NULL OR (interval_km IS NOT NULL AND warning_km >= 0 AND warning_km < interval_km))
            AND (warning_days IS NULL OR (interval_months IS NOT NULL AND warning_days >= 0))
            AND (warning_hours IS NULL OR (interval_hours IS NOT NULL AND warning_hours >= 0 AND warning_hours < interval_hours))
        )');
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_plan_versions ADD CONSTRAINT maint_plan_text_chk CHECK (LENGTH(TRIM(service_name)) > 0 AND LENGTH(TRIM(reason)) > 0)');
    }

    public function down(): void
    {
        // Guard before any DDL (MySQL DDL is not atomic).
        foreach (['maintenance_plan_versions', 'maintenance_plans'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori maintenance plan sudah tersedia.');
            }
        }

        Schema::dropIfExists('maintenance_plan_versions');
        Schema::dropIfExists('maintenance_plans');
    }
};
