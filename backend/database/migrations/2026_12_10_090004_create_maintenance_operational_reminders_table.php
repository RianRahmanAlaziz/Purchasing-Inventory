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
        Schema::create('maintenance_operational_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'maint_rem_profile_fk')->restrictOnDelete();
            $table->date('obligation_date');
            $table->foreignId('calendar_version_id')->constrained('maintenance_operational_calendar_versions', indexName: 'maint_rem_cal_ver_fk')->restrictOnDelete();
            $table->foreignId('pic_assignment_id')->constrained('maintenance_vehicle_pic_assignments', indexName: 'maint_rem_pic_fk')->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users', indexName: 'maint_rem_recipient_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName: 'maint_rem_actor_fk')->restrictOnDelete();
            // Channel is a label for an already-performed human action, never a dispatch instruction.
            $table->string('channel', 50);
            $table->text('note');
            $table->timestamp('reminded_at');
            $table->timestamp('created_at')->useCurrent();
            $table->uuid('idempotency_key')->unique('maint_rem_idem_uq');
            $table->char('fingerprint', 64);
            $table->index(['vehicle_profile_id', 'obligation_date', 'created_at', 'id'], 'maint_rem_profile_date_idx');
        });

        // Row-local constraints; actor/recipient, effective assignment/calendar,
        // overdue state, UUID/fingerprint format and server time require E2 Actions.
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_operational_reminders ADD CONSTRAINT maint_rem_time_chk CHECK (reminded_at <= created_at)');
        // LENGTH works on MySQL and SQLite; only non-emptiness is tested.
        \App\Support\Database\PortableCheck::add('ALTER TABLE maintenance_operational_reminders ADD CONSTRAINT maint_rem_text_chk CHECK (LENGTH(TRIM(channel)) > 0 AND LENGTH(TRIM(note)) > 0)');
    }

    public function down(): void
    {
        // MySQL DDL is not atomic. Never drop recorded follow-up history implicitly.
        if (DB::table('maintenance_operational_reminders')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori reminder operasional sudah tersedia.');
        }

        Schema::dropIfExists('maintenance_operational_reminders');
    }
};
