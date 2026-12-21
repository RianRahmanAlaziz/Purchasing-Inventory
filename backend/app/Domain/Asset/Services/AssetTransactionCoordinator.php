<?php

declare(strict_types=1);

namespace App\Domain\Asset\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class AssetTransactionCoordinator
{
    /**
     * Acquire as the first database operation inside the participating outer
     * write transaction. Callers must establish that ordering; this method
     * cannot detect locks already acquired by other code.
     */
    public function acquire(): void
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Koordinasi aset memerlukan transaksi aktif.');
        }

        $query = $connection->table('asset_transaction_coordination')->where('id', 1);
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            // SQLite ignores FOR UPDATE; acquire its write lock instead.
            $query->update(['id' => 1]);
        } elseif (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new LogicException('Driver koordinasi aset tidak didukung.');
        }

        if ($query->lockForUpdate()->first(['id']) === null) {
            throw new RuntimeException('Baris koordinasi aset tidak tersedia.');
        }
    }
}
