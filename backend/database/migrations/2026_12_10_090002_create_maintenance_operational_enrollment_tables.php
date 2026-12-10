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
        Schema::create('maintenance_operational_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'maint_enroll_profile_fk')->restrictOnDelete();
            $table->foreignId('calendar_id')->constrained('maintenance_operational_calendars', indexName: 'maint_enroll_calendar_fk')->restrictOnDelete();
            $table->date('effective_from');
            $table->boolean('eligible');
            $table->foreignId('changed_by')->constrained('users', indexName: 'maint_enroll_actor_fk')->restrictOnDelete();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['vehicle_profile_id', 'effective_from'], 'maint_enroll_profile_date_uq');
        });

        Schema::create('maintenance_vehicle_pic_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'maint_pic_profile_fk')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users', indexName: 'maint_pic_user_fk')->restrictOnDelete();
            $table->date('effective_from');
            $table->foreignId('changed_by')->constrained('users', indexName: 'maint_pic_actor_fk')->restrictOnDelete();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['vehicle_profile_id', 'effective_from'], 'maint_pic_profile_date_uq');
        });
    }

    public function down(): void
    {
        $tables = [
            'maintenance_vehicle_pic_assignments',
            'maintenance_operational_enrollments',
        ];

        // MySQL DDL is not transactional: reject before dropping either table.
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori kewajiban atau PIC kendaraan sudah tersedia.');
            }
        }

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
