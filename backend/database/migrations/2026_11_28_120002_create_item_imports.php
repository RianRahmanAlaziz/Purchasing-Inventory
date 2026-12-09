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
        Schema::create('item_imports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->string('fingerprint', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $table->string('status', 20);
            $table->unsignedInteger('created_count')->default(0);
            $table->json('item_ids');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('item_imports')->exists()) {
            throw new RuntimeException('Rollback ditolak: riwayat impor barang sudah digunakan. Gunakan forward fix agar audit dan idempotency tetap terjaga.');
        }
        Schema::dropIfExists('item_imports');
    }
};
