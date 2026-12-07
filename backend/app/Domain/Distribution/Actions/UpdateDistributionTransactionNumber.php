<?php

declare(strict_types=1);

namespace App\Domain\Distribution\Actions;

use App\Domain\Distribution\Models\Distribution;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class UpdateDistributionTransactionNumber
{
    public function execute(Distribution $distribution, ?string $number, User $actor): Distribution
    {
        if (! $actor->can('distribution.create')) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($distribution, $number, $actor): Distribution {
            $locked = Distribution::query()->lockForUpdate()->findOrFail($distribution->id);
            $number = $number === null ? null : trim($number);
            $number = $number === '' ? null : $number;
            $before = $locked->transaction_number;
            if ($before !== $number) {
                $locked->update(['transaction_number' => $number]);
                $locked->events()->create([
                    'actor_id' => $actor->id,
                    'action' => 'transaction_number_updated',
                    'from_status' => $locked->status,
                    'to_status' => $locked->status,
                    'notes' => $actor->name.' mengubah No. Transaksi dari '.($before ?? '—').' menjadi '.($number ?? '—').'.',
                    'created_at' => now(),
                ]);
            }

            return $locked->load(['company:id,name', 'sender:id,name', 'employee.department', 'items.item', 'items.movement', 'events']);
        }, attempts: 3);
    }
}
