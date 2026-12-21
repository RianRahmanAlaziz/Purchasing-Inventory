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
        if (! Schema::hasTable('purchase_order_number_sequences')) {
            Schema::create('purchase_order_number_sequences', function (Blueprint $table): void {
                $table->string('scope_key', 48)->primary();
                $table->unsignedBigInteger('last_number')->default(0);
            });
        }

        // Query the raw table: even soft-deleted documents reserve their numbers.
        $maxima = [];
        DB::table('purchase_orders')->select(['id', 'company_id', 'po_number'])
            ->chunkById(500, function ($orders) use (&$maxima): void {
                foreach ($orders as $order) {
                    // Understand existing PREFIX-NNNNNN and old collision suffixes.
                    // Custom legacy IDs and temporary ULIDs are never rewritten.
                    if (! preg_match('/^([A-Z][A-Z0-9]{1,7})-([0-9]+)(?:-[0-9]+)?$/iD', $order->po_number, $parts)) {
                        continue;
                    }
                    $digits = ltrim($parts[2], '0');
                    if (strlen($digits) > 18) {
                        throw new RuntimeException('Nomor PO historis melebihi kapasitas sequence.');
                    }
                    $number = (int) $digits;
                    $keys = ['prefix:'.strtoupper($parts[1])];
                    if ($order->company_id !== null) {
                        $keys[] = 'company:'.$order->company_id;
                    }
                    foreach ($keys as $key) {
                        $maxima[$key] = max($maxima[$key] ?? 0, $number);
                    }
                }
            });

        // Monotonic even if an interrupted migration must be resumed.
        foreach ($maxima as $key => $number) {
            DB::table('purchase_order_number_sequences')->insertOrIgnore([
                'scope_key' => $key,
                'last_number' => $number,
            ]);
            DB::table('purchase_order_number_sequences')
                ->where('scope_key', $key)->where('last_number', '<', $number)
                ->update(['last_number' => $number]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_order_number_sequences') && DB::table('purchase_order_number_sequences')->exists()) {
            throw new RuntimeException('Rollback ditolak: sequence PO sudah memiliki histori. Gunakan forward fix.');
        }

        Schema::dropIfExists('purchase_order_number_sequences');
    }
};
