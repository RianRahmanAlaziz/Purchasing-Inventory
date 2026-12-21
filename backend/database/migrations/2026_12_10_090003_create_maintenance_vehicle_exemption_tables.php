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
        Schema::create('maintenance_vehicle_exemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_profile_id')->constrained('maintenance_vehicle_profiles', indexName: 'maint_exempt_profile_fk')->restrictOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('status', 20)->default('requested');
            $table->text('reason');
            $table->foreignId('requested_by')->constrained('users', indexName: 'maint_exempt_requester_fk')->restrictOnDelete();
            $table->timestamp('requested_at')->useCurrent();
            $table->foreignId('decided_by')->nullable()->constrained('users', indexName: 'maint_exempt_decider_fk')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->index(['vehicle_profile_id', 'status', 'from_date', 'to_date'], 'maint_exempt_range_idx');
        });

        // MySQL CHECK supports row-local invariants; cross-row overlap,
        // permission, actor separation and state transitions belong to Actions.
        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT' => 'insert', 'UPDATE' => 'update'] as $operation => $suffix) {
                DB::unprepared("CREATE TRIGGER maint_exempt_validate_{$suffix}
                    BEFORE {$operation} ON maintenance_vehicle_exemptions
                    FOR EACH ROW WHEN NEW.from_date > NEW.to_date
                        OR NEW.status NOT IN ('requested', 'approved', 'rejected')
                    BEGIN SELECT RAISE(ABORT, 'Invalid vehicle exemption date or status'); END");
            }
        } else {
            DB::statement('ALTER TABLE maintenance_vehicle_exemptions ADD CONSTRAINT maint_exempt_date_chk CHECK (from_date <= to_date)');
            DB::statement("ALTER TABLE maintenance_vehicle_exemptions ADD CONSTRAINT maint_exempt_status_chk CHECK (status IN ('requested', 'approved', 'rejected'))");
        }

        Schema::create('maintenance_vehicle_exemption_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('exemption_id')->constrained('maintenance_vehicle_exemptions', indexName: 'maint_exempt_evt_request_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users', indexName: 'maint_exempt_evt_actor_fk')->restrictOnDelete();
            $table->string('action', 30);
            $table->json('before_payload')->nullable();
            $table->json('after_payload');
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['exemption_id', 'id'], 'maint_exempt_evt_history_idx');
        });
    }

    public function down(): void
    {
        $tables = [
            'maintenance_vehicle_exemption_events',
            'maintenance_vehicle_exemptions',
        ];

        // MySQL DDL is not atomic; check all history before any drop.
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Rollback ditolak: histori pengecualian kendaraan sudah tersedia.');
            }
        }

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
