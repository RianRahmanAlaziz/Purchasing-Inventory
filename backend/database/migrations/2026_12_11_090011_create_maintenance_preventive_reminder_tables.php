<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const IDENTITIES = [
        'maintenance_vehicle_profiles' => ['mpr_profile_asset_uq', ['id', 'asset_id']],
        'maintenance_plans' => ['mpr_plan_profile_uq', ['vehicle_profile_id', 'id']],
        'maintenance_service_cycles' => ['mpr_cycle_plan_uq', ['plan_id', 'id']],
        'maintenance_document_requirements' => ['mpr_req_profile_uq', ['vehicle_profile_id', 'id']],
        'maintenance_document_checks' => ['mpr_check_req_uq', ['requirement_id', 'id']],
        'maintenance_vehicle_pic_assignments' => ['mpr_pic_identity_uq', ['vehicle_profile_id', 'id', 'user_id']],
    ];

    public function up(): void
    {
        foreach (self::IDENTITIES as $table => [$name, $columns]) {
            Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $name));
        }
        Schema::create('maintenance_reminder_config_versions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained('companies', indexName: 'mpr_cfg_company_fk')->restrictOnDelete();
            $t->date('effective_from');
            $t->boolean('enabled')->default(false);
            $t->string('channel', 16)->default('in_app');
            $t->string('timezone', 32)->default('Asia/Jakarta');
            $t->string('scan_time', 5)->default('08:00');
            $t->unsignedSmallInteger('repeat_days')->default(7);
            $t->unsignedTinyInteger('max_attempts')->default(3);
            $t->foreignId('published_by')->constrained('users', indexName: 'mpr_cfg_actor_fk')->restrictOnDelete();
            $t->dateTime('published_at');
            $t->text('reason');
            $t->unique(['company_id', 'effective_from'], 'mpr_cfg_date_uq');
            $t->unique(['company_id', 'id'], 'mpr_cfg_company_uq');
        });
        Schema::create('maintenance_reminder_ga_recipients', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('config_version_id')->constrained('maintenance_reminder_config_versions', indexName: 'mpr_ga_cfg_fk')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users', indexName: 'mpr_ga_user_fk')->restrictOnDelete();
            $t->unique(['config_version_id', 'user_id'], 'mpr_ga_user_uq');
        });
        Schema::create('maintenance_reminder_signals', function (Blueprint $t): void {
            $t->id();
            $t->char('signal_key', 64)->unique('mpr_signal_key_uq');
            $t->foreignId('owner_company_id')->constrained('companies', indexName: 'mpr_sig_company_fk')->restrictOnDelete();
            $t->unsignedBigInteger('vehicle_profile_id');
            $t->unsignedBigInteger('asset_id');
            $t->string('kind', 24);
            $t->string('stage', 24);
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->unsignedBigInteger('cycle_id')->nullable();
            $t->unsignedBigInteger('requirement_id')->nullable();
            $t->unsignedBigInteger('document_version_id')->nullable();
            $t->unsignedBigInteger('check_id')->nullable();
            $t->date('as_of_date');
            $t->dateTime('created_at');
            $t->json('details');
            $t->foreign(['vehicle_profile_id', 'asset_id'], 'mpr_sig_profile_fk')->references(['id', 'asset_id'])->on('maintenance_vehicle_profiles')->restrictOnDelete();
            $t->foreign(['vehicle_profile_id', 'plan_id'], 'mpr_sig_plan_fk')->references(['vehicle_profile_id', 'id'])->on('maintenance_plans')->restrictOnDelete();
            $t->foreign(['plan_id', 'cycle_id'], 'mpr_sig_cycle_fk')->references(['plan_id', 'id'])->on('maintenance_service_cycles')->restrictOnDelete();
            $t->foreign(['vehicle_profile_id', 'requirement_id'], 'mpr_sig_req_fk')->references(['vehicle_profile_id', 'id'])->on('maintenance_document_requirements')->restrictOnDelete();
            $t->foreign(['requirement_id', 'document_version_id'], 'mpr_sig_doc_fk')->references(['requirement_id', 'id'])->on('maintenance_document_versions')->restrictOnDelete();
            $t->foreign(['requirement_id', 'check_id'], 'mpr_sig_check_fk')->references(['requirement_id', 'id'])->on('maintenance_document_checks')->restrictOnDelete();
            $t->unique(['owner_company_id', 'vehicle_profile_id', 'plan_id', 'cycle_id', 'stage'], 'mpr_sig_service_uq');
            $t->unique(['owner_company_id', 'vehicle_profile_id', 'requirement_id', 'document_version_id', 'stage'], 'mpr_sig_expiry_uq');
            $t->unique(['owner_company_id', 'vehicle_profile_id', 'requirement_id', 'check_id', 'stage'], 'mpr_sig_check_uq');
            $t->unique(['id', 'owner_company_id', 'vehicle_profile_id', 'stage'], 'mpr_sig_scope_uq');
            $t->index(['owner_company_id', 'kind', 'created_at', 'id'], 'mpr_sig_history_idx');
        });
        Schema::create('maintenance_reminder_deliveries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('signal_id');
            $t->unsignedBigInteger('owner_company_id');
            $t->unsignedBigInteger('vehicle_profile_id');
            $t->string('stage', 24);
            $t->unsignedBigInteger('config_version_id');
            $t->foreignId('recipient_user_id')->constrained('users', indexName: 'mpr_del_user_fk')->restrictOnDelete();
            // GA and PIC may resolve to the same user. Preserve both sources
            // without producing two intents for the same recipient.
            $t->unsignedBigInteger('ga_user_id')->nullable();
            $t->unsignedBigInteger('pic_assignment_id')->nullable();
            $t->string('channel', 16)->default('in_app');
            $t->unsignedInteger('repeat_slot')->default(0);
            $t->date('scheduled_for');
            $t->dateTime('created_at');
            $t->foreign(['signal_id', 'owner_company_id', 'vehicle_profile_id', 'stage'], 'mpr_del_sig_fk')
                ->references(['id', 'owner_company_id', 'vehicle_profile_id', 'stage'])->on('maintenance_reminder_signals')->restrictOnDelete();
            $t->foreign(['owner_company_id', 'config_version_id'], 'mpr_del_cfg_fk')->references(['company_id', 'id'])->on('maintenance_reminder_config_versions')->restrictOnDelete();
            $t->foreign(['config_version_id', 'ga_user_id'], 'mpr_del_ga_fk')->references(['config_version_id', 'user_id'])->on('maintenance_reminder_ga_recipients')->restrictOnDelete();
            $t->foreign(['vehicle_profile_id', 'pic_assignment_id', 'recipient_user_id'], 'mpr_del_pic_fk')
                ->references(['vehicle_profile_id', 'id', 'user_id'])->on('maintenance_vehicle_pic_assignments')->restrictOnDelete();
            $t->unique(['signal_id', 'recipient_user_id', 'channel', 'repeat_slot'], 'mpr_del_dedupe_uq');
            $t->unique(['signal_id', 'id'], 'mpr_del_identity_uq');
            $t->index(['scheduled_for', 'id'], 'mpr_del_schedule_idx');
        });
        Schema::create('maintenance_reminder_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('signal_id')->constrained('maintenance_reminder_signals', indexName: 'mpr_evt_sig_fk')->restrictOnDelete();
            $t->unsignedBigInteger('delivery_id')->nullable();
            $t->string('event', 24);
            $t->unsignedTinyInteger('attempt_no')->default(0);
            $t->unsignedTinyInteger('terminal_slot')->nullable();
            $t->unsignedTinyInteger('outcome_slot')->nullable();
            $t->date('blocked_day')->nullable();
            // Snapshot of actual inbox notification UUID; no FK to the
            // shared inbox, whose retention policy is separate.
            $t->uuid('notification_id')->nullable()->unique('mpr_evt_notification_uq');
            $t->string('reason_code', 80);
            $t->dateTime('created_at');
            $t->foreign(['signal_id', 'delivery_id'], 'mpr_evt_delivery_fk')->references(['signal_id', 'id'])->on('maintenance_reminder_deliveries')->restrictOnDelete();
            $t->unique(['delivery_id', 'event', 'attempt_no'], 'mpr_evt_attempt_uq');
            $t->unique(['delivery_id', 'terminal_slot'], 'mpr_evt_terminal_uq');
            $t->unique(['delivery_id', 'attempt_no', 'outcome_slot'], 'mpr_evt_outcome_uq');
            $t->unique(['signal_id', 'blocked_day'], 'mpr_evt_blocked_uq');
            $t->index(['signal_id', 'id'], 'mpr_evt_history_idx');
        });

        // Portable row-local CHECKs. Cross-row chronology, authorization,
        // fresh signals, active config, repeat cadence and worker state
        // transitions belong to the Actions/queue stages.
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_reminder_config_versions ADD CONSTRAINT mpr_cfg_policy_chk CHECK (
            enabled IN (0,1) AND channel = 'in_app' AND timezone = 'Asia/Jakarta' AND scan_time = '08:00'
            AND repeat_days = 7 AND max_attempts BETWEEN 1 AND 10 AND LENGTH(TRIM(reason)) > 0
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_reminder_signals ADD CONSTRAINT mpr_sig_kind_chk CHECK (
            LENGTH(signal_key) = 64 AND (
                (kind = 'service' AND stage IN ('due_soon','due','overdue')
                    AND plan_id IS NOT NULL AND cycle_id IS NOT NULL AND requirement_id IS NULL AND document_version_id IS NULL AND check_id IS NULL)
                OR (kind = 'document_expiry' AND stage IN ('expiring_soon','expires_today','expired')
                    AND plan_id IS NULL AND cycle_id IS NULL AND requirement_id IS NOT NULL AND document_version_id IS NOT NULL AND check_id IS NULL)
                OR (kind = 'document_check' AND stage IN ('due_soon','due','overdue')
                    AND plan_id IS NULL AND cycle_id IS NULL AND requirement_id IS NOT NULL AND document_version_id IS NULL AND check_id IS NOT NULL)
            )
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_reminder_deliveries ADD CONSTRAINT mpr_del_policy_chk CHECK (
            channel = 'in_app' AND (repeat_slot = 0 OR stage IN ('overdue','expired'))
            AND (ga_user_id IS NOT NULL OR pic_assignment_id IS NOT NULL)
            AND (ga_user_id IS NULL OR ga_user_id = recipient_user_id)
        )");
        \App\Support\Database\PortableCheck::add("ALTER TABLE maintenance_reminder_events ADD CONSTRAINT mpr_evt_shape_chk CHECK (
            LENGTH(TRIM(reason_code)) > 0 AND (
                (event = 'blocked_no_recipient' AND delivery_id IS NULL AND blocked_day IS NOT NULL AND attempt_no = 0
                    AND terminal_slot IS NULL AND outcome_slot IS NULL AND notification_id IS NULL)
                OR (delivery_id IS NOT NULL AND blocked_day IS NULL AND (
                    (event = 'queued' AND attempt_no = 0 AND terminal_slot IS NULL AND outcome_slot IS NULL AND notification_id IS NULL)
                    OR (event = 'attempt_started' AND attempt_no BETWEEN 1 AND 10 AND terminal_slot IS NULL AND outcome_slot IS NULL AND notification_id IS NULL)
                    OR (event = 'retryable_failure' AND attempt_no BETWEEN 1 AND 10 AND terminal_slot IS NULL AND outcome_slot IS NOT NULL AND outcome_slot = 1 AND notification_id IS NULL)
                    OR (event IN ('sent','failed') AND attempt_no BETWEEN 1 AND 10 AND terminal_slot IS NOT NULL AND terminal_slot = 1
                        AND outcome_slot IS NOT NULL AND outcome_slot = 1
                        AND ((event = 'sent' AND notification_id IS NOT NULL AND LENGTH(notification_id) = 36) OR (event = 'failed' AND notification_id IS NULL)))
                    OR (event = 'suppressed' AND attempt_no BETWEEN 0 AND 10 AND terminal_slot IS NOT NULL AND terminal_slot = 1
                        AND outcome_slot IS NOT NULL AND outcome_slot = 1 AND notification_id IS NULL)
                ))
            )
        )");
    }

    public function down(): void
    {
        $tables = ['maintenance_reminder_events', 'maintenance_reminder_deliveries', 'maintenance_reminder_signals',
            'maintenance_reminder_ga_recipients', 'maintenance_reminder_config_versions'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori preventive reminder sudah tersedia.');
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::IDENTITIES as $table => [$name, $columns]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique($name));
        }
    }
};
