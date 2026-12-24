<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('maintenance_opening_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('file_sha256', 64);
            $table->unsignedSmallInteger('row_count');
            $table->json('response_payload');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_opening_imports')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori import sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_opening_imports');
    }
};
