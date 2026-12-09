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
        foreach (['goods_receipts', 'distributions'] as $name) {
            if (! Schema::hasColumn($name, 'creation_key')) {
                Schema::table($name, fn (Blueprint $table) => $table->uuid('creation_key')->nullable()->unique());
            }
            if (! Schema::hasColumn($name, 'creation_fingerprint')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('creation_fingerprint', 64)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['goods_receipts', 'distributions'] as $name) {
            if (DB::table($name)->whereNotNull('creation_key')->exists()) {
                throw new RuntimeException('Rollback ditolak: kunci permintaan dokumen telah digunakan. Pertahankan audit dan perlindungan retry melalui forward fix.');
            }
        }
        foreach (['goods_receipts', 'distributions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropUnique(['creation_key']);
                $table->dropColumn(['creation_key', 'creation_fingerprint']);
            });
        }
    }
};
