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
        Schema::create('maintenance_company_scope_modes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->string('before_mode', 16);
            $table->string('mode', 16);
            $table->text('reason');
            $table->dateTime('created_at');
            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->unique(['user_id', 'sequence_no'], 'maint_mode_sequence_uq');
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_company_scope_modes')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori mode akses PT tersedia.');
        }
        Schema::dropIfExists('maintenance_company_scope_modes');
    }
};
