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
        Schema::table('categories', function (Blueprint $table): void {
            // Explicit opt-in. Never infer membership from name/code.
            $table->boolean('is_atk')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('categories')->where('is_atk', true)->exists()) {
            throw new RuntimeException('Rollback ditolak: klasifikasi ATK sudah digunakan.');
        }
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropColumn('is_atk');
        });
    }
};
