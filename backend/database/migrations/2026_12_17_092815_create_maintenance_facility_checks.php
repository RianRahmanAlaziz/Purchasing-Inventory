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
        Schema::create('maintenance_facility_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('check_no', 80)->unique();

            $table->foreignId('company_id')
                ->constrained('companies')->restrictOnDelete();

            $table->foreignId('asset_id')->nullable()
                ->constrained('maintenance_assets')->restrictOnDelete();

            $table->foreignId('assigned_to')
                ->constrained('users')->restrictOnDelete();

            $table->foreignId('created_by')
                ->constrained('users')->restrictOnDelete();

            $table->string('check_type', 30);
            $table->string('location', 200);
            $table->date('scheduled_on');
            $table->date('period_start');
            $table->date('period_end');
            $table->json('checklist');
            $table->string('status', 20)->default('scheduled');

            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');

            $table->index(
                ['company_id', 'check_type', 'scheduled_on'],
                'mfc_company_type_schedule_idx'
            );

            $table->index(
                ['assigned_to', 'status'],
                'mfc_assigned_status_idx'
            );
        });

        Schema::create('maintenance_facility_check_events', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('check_id')->unique()
                ->constrained('maintenance_facility_checks')
                ->restrictOnDelete();

            $table->foreignId('actor_id')
                ->constrained('users')->restrictOnDelete();

            $table->string('event_type', 20);
            $table->json('results')->nullable();
            $table->text('reason')->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');
        });

        Schema::create('maintenance_facility_followups', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('check_id')
                ->constrained('maintenance_facility_checks')
                ->restrictOnDelete();

            $table->unsignedInteger('item_no');

            $table->foreignId('request_id')->unique()
                ->constrained('maintenance_requests')
                ->restrictOnDelete();

            $table->foreignId('created_by')
                ->constrained('users')->restrictOnDelete();

            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');

            $table->unique(['check_id', 'item_no']);
        });
    }

    public function down(): void
    {
        foreach (
            [
                'maintenance_facility_followups',
                'maintenance_facility_check_events',
                'maintenance_facility_checks',
            ] as $table
        ) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    'Rollback ditolak: histori inspeksi fasilitas tersedia.'
                );
            }
        }

        Schema::dropIfExists('maintenance_facility_followups');
        Schema::dropIfExists('maintenance_facility_check_events');
        Schema::dropIfExists('maintenance_facility_checks');
    }
};
