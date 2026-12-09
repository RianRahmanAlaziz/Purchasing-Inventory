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
        if (! Schema::hasColumn('companies', 'po_prefix')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('po_prefix', 8)->nullable();
            });
        }
        if (! Schema::hasIndex('companies', 'companies_po_prefix_unique')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->unique('po_prefix');
            });
        }
        if (! Schema::hasColumn('purchase_orders', 'po_number_prefix')) {
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->string('po_number_prefix', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        if ((Schema::hasColumn('companies', 'po_prefix') && DB::table('companies')->whereNotNull('po_prefix')->exists())
            || (Schema::hasColumn('purchase_orders', 'po_number_prefix') && DB::table('purchase_orders')->whereNotNull('po_number_prefix')->exists())) {
            throw new RuntimeException('Rollback ditolak: kode PT atau penomoran PO baru sudah digunakan. Gunakan forward fix agar identitas dokumen tetap tersimpan.');
        }
        if (Schema::hasColumn('purchase_orders', 'po_number_prefix')) {
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->dropColumn('po_number_prefix');
            });
        }
        if (Schema::hasColumn('companies', 'po_prefix')) {
            if (Schema::hasIndex('companies', 'companies_po_prefix_unique')) {
                Schema::table('companies', function (Blueprint $table): void {
                    $table->dropUnique('companies_po_prefix_unique');
                });
            }
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('po_prefix');
            });
        }
    }
};
