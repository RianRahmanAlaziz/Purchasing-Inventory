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
        if (! Schema::hasColumn('distributions', 'transaction_number')) {
            Schema::table('distributions', function (Blueprint $table): void {
                $table->string('transaction_number', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('distributions', 'transaction_number')) {
            return;
        }
        if (DB::table('distributions')->whereNotNull('transaction_number')->exists()) {
            throw new RuntimeException('Rollback ditolak: nomor transaksi distribusi sudah diisi. Gunakan forward fix agar informasi tetap tersimpan.');
        }
        Schema::table('distributions', function (Blueprint $table): void {
            $table->dropColumn('transaction_number');
        });
    }
};
