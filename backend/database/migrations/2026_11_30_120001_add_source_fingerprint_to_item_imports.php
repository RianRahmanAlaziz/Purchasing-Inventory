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
        if (! Schema::hasColumn('item_imports', 'source_fingerprint')) {
            Schema::table('item_imports', function (Blueprint $table): void {
                $table->string('source_fingerprint', 64)->nullable();
            });
        }
        $hasUnique = collect(Schema::getIndexes('item_imports'))->contains(
            static fn (array $index): bool => $index['unique'] && $index['columns'] === ['source_fingerprint'],
        );
        if (! $hasUnique) {
            Schema::table('item_imports', function (Blueprint $table): void {
                $table->unique('source_fingerprint');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('item_imports', 'source_fingerprint')) {
            return;
        }
        if (DB::table('item_imports')->whereNotNull('source_fingerprint')->exists()) {
            throw new RuntimeException('Rollback ditolak: perlindungan impor berulang sudah dipakai. Gunakan forward fix agar riwayat dan pencegahan duplikasi terjaga.');
        }
        Schema::table('item_imports', function (Blueprint $table): void {
            $table->dropUnique(['source_fingerprint']);
            $table->dropColumn('source_fingerprint');
        });
    }
};
