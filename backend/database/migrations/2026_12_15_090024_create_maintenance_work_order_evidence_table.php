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
        Schema::create('maintenance_work_order_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained('maintenance_work_orders')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('storage_key', 100)->unique('maint_wo_ev_storage_uq');
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->char('idempotency_key', 36)->unique('maint_wo_ev_idem_uq');
            $table->dateTime('created_at');
            $table->index(['work_order_id', 'id'], 'maint_wo_ev_order_idx');
            $table->foreign(['work_order_id', 'sequence_no'], 'maint_wo_ev_sequence_fk')
                ->references(['work_order_id', 'sequence_no'])->on('maintenance_work_order_events')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_work_order_evidence')->exists()) {
            throw new RuntimeException('Rollback ditolak: bukti pekerjaan sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_work_order_evidence');
    }
};
