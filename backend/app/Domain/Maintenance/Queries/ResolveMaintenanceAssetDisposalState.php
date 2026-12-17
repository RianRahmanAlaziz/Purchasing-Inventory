<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use Carbon\CarbonImmutable;

final class ResolveMaintenanceAssetDisposalState
{
    public function resolve(MaintenanceAssetDisposal $disposal, bool $lock = false): array
    {
        $query = $disposal->events();
        if ($lock) {
            $query->lockForUpdate();
        }

        $status = 'requested';
        $sequence = 0;
        $previous = $disposal->created_at;
        foreach ($query->get() as $event) {
            $target = match ([$status, $event->event_type]) {
                ['requested', 'approve'] => 'approved',
                ['requested', 'reject'] => 'rejected',
                ['requested', 'cancel'], ['approved', 'cancel'] => 'cancelled',
                ['approved', 'complete'] => 'completed',
                default => null,
            };
            if ($target === null || $event->sequence_no !== $sequence + 1
                || $event->from_status !== $status || $event->to_status !== $target
                || $event->created_at->lessThan($previous)
                || $event->created_at->greaterThan(CarbonImmutable::now('UTC'))
                || trim($event->reason) === ''
                || ($event->event_type === 'approve' && (int) $event->actor_id === (int) $disposal->requested_by)
                || ($event->event_type === 'complete' && trim((string) $event->release_reference) === '')) {
                return ['status' => 'unknown', 'sequence_no' => null];
            }
            $status = $target;
            $sequence++;
            $previous = $event->created_at;
        }

        return $status === $disposal->status
            ? ['status' => $status, 'sequence_no' => $sequence]
            : ['status' => 'unknown', 'sequence_no' => null];
    }
}

