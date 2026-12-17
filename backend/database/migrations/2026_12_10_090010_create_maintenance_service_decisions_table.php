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
        Schema::table('maintenance_service_submissions', function (Blueprint $table): void {
            $table->unique(['plan_id', 'id'], 'maint_sub_identity_uq');
        });

        Schema::create('maintenance_service_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('maintenance_plans', indexName: 'maint_dec_plan_fk')->restrictOnDelete();
            $table->unsignedBigInteger('submission_id');
            $table->string('decision', 12);
            $table->foreignId('decided_by')->constrained('users', indexName: 'maint_dec_actor_fk')->restrictOnDelete();
            $table->dateTime('decided_at');
            $table->text('reason');
            $table->unsignedBigInteger('service_record_id')->nullable();
            $table->unsignedBigInteger('successor_cycle_id')->nullable();
            $table->json('previous_due')->nullable();
            $table->foreign(['plan_id', 'submission_id'], 'maint_dec_sub_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_submissions')->restrictOnDelete();
            $table->foreign(['plan_id', 'service_record_id'], 'maint_dec_srv_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_records')->restrictOnDelete();
            $table->foreign(['plan_id', 'successor_cycle_id'], 'maint_dec_cycle_fk')
                ->references(['plan_id', 'id'])->on('maintenance_service_cycles')->restrictOnDelete();
            $table->unique('submission_id', 'maint_dec_sub_uq');
            $table->unique('service_record_id', 'maint_dec_srv_uq');
            $table->unique('successor_cycle_id', 'maint_dec_cycle_uq');
            $table->index(['plan_id', 'id'], 'maint_dec_history_idx');
        });

        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_service_decisions ADD CONSTRAINT maint_dec_state_chk CHECK (
            (decision = 'approved' AND service_record_id IS NOT NULL AND successor_cycle_id IS NOT NULL)
            OR (decision = 'rejected' AND service_record_id IS NULL AND successor_cycle_id IS NULL AND previous_due IS NULL)
        )");
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_service_decisions ADD CONSTRAINT maint_dec_reason_chk CHECK (LENGTH(TRIM(reason)) > 0)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_service_decisions')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori keputusan servis sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_service_decisions');
        Schema::table('maintenance_service_submissions', function (Blueprint $table): void {
            $table->dropUnique('maint_sub_identity_uq');
        });
    }
};
