<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('maintenance_user_company_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->boolean('is_granted');
            $table->text('reason');
            $table->dateTime('created_at');
            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->unique(['user_id', 'company_id', 'sequence_no'], 'maint_scope_sequence_uq');
        });
    }
    public function down(): void
    {
        if (DB::table('maintenance_user_company_scopes')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori akses PT tersedia.');
        }
        Schema::dropIfExists('maintenance_user_company_scopes');
    }
};
