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
        Schema::create('maintenance_reminder_queue_recoveries', function (Blueprint $table): void {
            $table->foreignId('delivery_id')->primary()->constrained('maintenance_reminder_deliveries')->restrictOnDelete();
            // Job ID is historical evidence, not a FK to a transient queue row.
            $table->unsignedBigInteger('job_id');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_reminder_queue_recoveries')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori recovery reminder sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_reminder_queue_recoveries');
    }
};
