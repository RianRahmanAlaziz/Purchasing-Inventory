<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Purchasing\Models\PurchaseOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class AssignPurchaseOrderNumber
{
    private const MAX_NUMBER = 999999999999999999;

    public function execute(PurchaseOrder $po, string $prefix): void
    {
        if (DB::transactionLevel() === 0 || ! $po->exists || preg_match('/^[A-Z][A-Z0-9]{1,7}$/D', $prefix) !== 1) {
            throw new LogicException('Alokasi nomor PO harus dilakukan dalam transaksi dengan kode PT yang valid.');
        }

        // Keep both the issuer's high-water mark and the prefix namespace.
        // A changed/reused prefix cannot reuse a historical document number.
        $keys = ['prefix:'.$prefix];
        if ($po->company_id !== null) {
            $keys[] = 'company:'.$po->company_id;
        }
        sort($keys, SORT_STRING);

        $last = 0;
        foreach ($keys as $key) {
            DB::table('purchase_order_number_sequences')->insertOrIgnore([
                'scope_key' => $key,
                'last_number' => 0,
            ]);
            $sequence = DB::table('purchase_order_number_sequences')
                ->where('scope_key', $key)->lockForUpdate()->first();
            if ($sequence === null) {
                throw new LogicException('Sequence nomor PO tidak tersedia.');
            }
            $last = max($last, (int) $sequence->last_number);
        }

        // The globally unique po_number remains the final collision guard.
        // Retry only number assignment, using a savepoint under the caller's transaction.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if ($last >= self::MAX_NUMBER) {
                throw new RuntimeException('Kapasitas penomoran PO terlampaui.');
            }
            $number = ++$last;
            $candidate = $prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);

            try {
                DB::transaction(function () use ($po, $prefix, $candidate): void {
                    $po->po_number_prefix = $prefix;
                    $po->po_number = $candidate;
                    $po->save();
                });
            } catch (UniqueConstraintViolationException $exception) {
                // A historical or out-of-band writer may already own this code.
                if (PurchaseOrder::withTrashed()->where('po_number', $candidate)->lockForUpdate()->first(['id']) === null) {
                    throw $exception;
                }

                continue;
            }

            DB::table('purchase_order_number_sequences')
                ->whereIn('scope_key', $keys)->update(['last_number' => $number]);

            return;
        }

        throw new RuntimeException('Nomor PO belum dapat dialokasikan. Periksa histori penomoran.');
    }
}
