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
        Schema::create('asset_transaction_coordination', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('asset_transaction_coordination')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_transaction_coordination');
    }
};
