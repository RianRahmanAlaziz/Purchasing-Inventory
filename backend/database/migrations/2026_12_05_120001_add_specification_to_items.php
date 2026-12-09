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
        if (! Schema::hasColumn('items', 'specification')) {
            Schema::table('items', function (Blueprint $table): void {
                $table->text('specification')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('items', 'specification')) {
            return;
        }
        if (DB::table('items')->whereNotNull('specification')->exists()) {
            throw new RuntimeException('Rollback ditolak: spesifikasi barang sudah diisi. Gunakan forward fix agar informasi tetap tersimpan.');
        }
        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn('specification');
        });
    }
};
