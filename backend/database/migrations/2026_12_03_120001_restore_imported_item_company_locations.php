<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('item_imports')->where('status', 'completed')->whereNotNull('company_id')
            ->orderBy('id')->chunkById(100, function (Collection $imports): void {
                foreach ($imports as $import) {
                    try {
                        $ids = json_decode((string) $import->item_ids, true, flags: JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        continue;
                    }
                    if (! is_array($ids) || ! array_is_list($ids)) {
                        continue;
                    }
                    $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => (is_int($id) || is_string($id))
                        && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
                    )));
                    if ($ids === []) {
                        continue;
                    }

                    DB::transaction(function () use ($import, $ids): void {
                        $items = DB::table('items')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
                        $company = DB::table('companies')->where('id', $import->company_id)
                            ->whereNull('deleted_at')->sharedLock()->first(['id']);
                        if ($company === null || $items->isEmpty()) {
                            return;
                        }
                        $existing = DB::table('inventory_balances')->whereIn('item_id', $items)
                            ->where('location_key', $company->id)->lockForUpdate()->pluck('item_id');
                        $timestamp = now();
                        $rows = $items->diff($existing)->map(static fn (int $itemId): array => [
                            'item_id' => $itemId, 'company_id' => $company->id, 'location_key' => $company->id,
                            'quantity' => '0.000', 'created_at' => $timestamp, 'updated_at' => $timestamp,
                        ])->values()->all();
                        if ($rows !== []) {
                            // The import records the selected PT; this restores membership, never stock quantity.
                            DB::table('inventory_balances')->insert($rows);
                        }
                    }, attempts: 3);
                }
            });
    }

    public function down(): void
    {
        // Keep restored PT membership: later stock activity cannot safely be separated from this data repair.
    }
};
