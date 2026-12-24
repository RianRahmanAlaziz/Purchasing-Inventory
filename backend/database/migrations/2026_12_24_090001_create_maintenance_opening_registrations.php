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
        Schema::create('maintenance_opening_registrations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asset_id')->unique()->constrained('maintenance_assets')->restrictOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('registered_by')->constrained('users')->restrictOnDelete();
            $table->string('method', 20);
            $table->string('legacy_reference', 80)->nullable();
            $table->date('acquired_on')->nullable();
            $table->text('reason');
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->json('response_payload');
            $table->timestamp('created_at');
            $table->unique(['company_id', 'legacy_reference'], 'maint_open_company_ref_uq');
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_opening_registrations')->exists()) {
            throw new RuntimeException('Rollback ditolak: registrasi aset awal sudah tercatat.');
        }

        Schema::dropIfExists('maintenance_opening_registrations');
    }
};
