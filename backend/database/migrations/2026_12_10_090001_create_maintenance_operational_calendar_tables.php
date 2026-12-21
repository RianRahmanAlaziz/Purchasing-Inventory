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
        Schema::create('maintenance_operational_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('maintenance_operational_calendar_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->constrained('maintenance_operational_calendars', indexName: 'maint_cal_ver_cal_fk')->restrictOnDelete();
            $table->date('effective_from');
            $table->json('working_days');
            $table->foreignId('published_by')->constrained('users', indexName: 'maint_cal_ver_actor_fk')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->text('reason');
            $table->unique(['calendar_id', 'effective_from'], 'maint_cal_ver_date_uq');
        });

        Schema::create('maintenance_operational_calendar_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->constrained('maintenance_operational_calendars', indexName: 'maint_cal_evt_cal_fk')->restrictOnDelete();
            $table->foreignId('version_id')->constrained('maintenance_operational_calendar_versions', indexName: 'maint_cal_evt_ver_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName: 'maint_cal_evt_actor_fk')->restrictOnDelete();
            $table->string('action', 30);
            $table->json('before_payload')->nullable();
            $table->json('after_payload');
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->unique('version_id', 'maint_cal_evt_ver_uq');
            $table->index(['calendar_id', 'id'], 'maint_cal_evt_history_idx');
        });

        // Stable parent for serializing first and subsequent publications.
        Schema::create('maintenance_national_holiday_years', function (Blueprint $table): void {
            $table->unsignedSmallInteger('year')->primary();
        });

        Schema::create('maintenance_national_holiday_sets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->foreign('year', 'maint_hol_set_year_fk')->references('year')->on('maintenance_national_holiday_years')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('source_reference', 1000);
            $table->boolean('verified_complete')->default(false);
            $table->foreignId('published_by')->constrained('users', indexName: 'maint_hol_set_actor_fk')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->text('reason');
            $table->unique(['year', 'effective_from'], 'maint_hol_set_date_uq');
        });

        Schema::create('maintenance_national_holidays', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('holiday_set_id')->constrained('maintenance_national_holiday_sets', indexName: 'maint_hol_day_set_fk')->restrictOnDelete();
            $table->date('holiday_date');
            $table->string('name', 200);
            $table->unique(['holiday_set_id', 'holiday_date'], 'maint_hol_day_date_uq');
        });
    }

    public function down(): void
    {
        $tables = [
            'maintenance_national_holidays', 'maintenance_national_holiday_sets',
            'maintenance_national_holiday_years', 'maintenance_operational_calendar_events',
            'maintenance_operational_calendar_versions', 'maintenance_operational_calendars',
        ];

        // MySQL DDL is not atomic. Check before dropping any table.
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori kalender operasional atau libur nasional sudah tersedia.');
            }
        }

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
