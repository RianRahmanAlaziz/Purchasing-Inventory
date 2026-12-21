<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('maintenance_assets', function (Blueprint $table): void {
            $table->foreignId('office_asset_id')
                ->nullable()
                ->unique()
                ->constrained('office_assets')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (
            DB::table('maintenance_assets')
            ->whereNotNull('office_asset_id')
            ->exists()
        ) {
            throw new RuntimeException(
                'Rollback ditolak: terdapat aset Maintenance yang sudah terhubung dengan aset Inventory.'
            );
        }

        Schema::table('maintenance_assets', function (Blueprint $table): void {
            $table->dropForeign(['office_asset_id']);
            $table->dropUnique(['office_asset_id']);
            $table->dropColumn('office_asset_id');
        });
    }
};
