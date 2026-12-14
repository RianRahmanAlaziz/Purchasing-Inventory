<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use Carbon\CarbonImmutable;

/**
 * Internal current-history projection, not authorization or a transition action.
 * Scope is the recorded review snapshot, never an entitlement or current owner.
 */
final class ResolveMaintenanceRequestState
{
    public function resolve(MaintenanceRequest $request, CarbonImmutable $at, bool $lockForUpdate = false): array
    {
        if ($request->created_at->greaterThan($at)) {
            return $this->invalid();
        }

        $state = 'requested';
        $sequence = 0;
        $last = $request->created_at;
        $reviewer = null;
        $asset = null;
        $company = null;
        // Always query current history rather than trust a loaded relation.
        // Write Actions may request a current locking read after locking the parent
        // in their transaction, rather than a potentially stale MySQL snapshot.
        $history = $request->transitions();
        if ($lockForUpdate) {
            $history->lockForUpdate();
        }
        foreach ($history->get() as $event) {
            if ($event->sequence_no !== $sequence + 1 || $event->from_status !== $state
                || $event->created_at->lessThan($last) || $event->created_at->greaterThan($at)
                || trim($event->reason) === '') {
                return $this->invalid();
            }
            $allowed = match ($state) {
                'requested' => ['reviewed', 'cancelled'],
                'reviewed' => ['approved', 'rejected', 'cancelled'],
                'approved' => ['closed_without_wo', 'cancelled'],
                default => [],
            };
            if (! in_array($event->to_status, $allowed, true)) {
                return $this->invalid();
            }
            if ($event->to_status === 'reviewed') {
                if ($event->reviewed_asset_id === null || $event->reviewed_company_id === null) {
                    return $this->invalid();
                }
                $reviewer = (int) $event->actor_id;
                $asset = (int) $event->reviewed_asset_id;
                $company = (int) $event->reviewed_company_id;
            } elseif ($event->reviewed_asset_id !== null || $event->reviewed_company_id !== null) {
                return $this->invalid();
            }
            if (in_array($event->to_status, ['approved', 'rejected'], true)
                && in_array((int) $event->actor_id, [$reviewer, (int) $request->recorded_by, (int) $request->requester_id], true)) {
                // Conservative provisional separation: reviewer, original
                // recorder and known requester cannot decide their own report.
                return $this->invalid();
            }
            if ($event->to_status === 'closed_without_wo'
                ? ($event->resolution_note === null || trim($event->resolution_note) === '')
                : $event->resolution_note !== null) {
                return $this->invalid();
            }
            $state = $event->to_status;
            $sequence = $event->sequence_no;
            $last = $event->created_at;
        }

        return [
            'status' => $state, 'reason_code' => 'recorded_history',
            'sequence_no' => $sequence, 'reviewed_asset_id' => $asset,
            'reviewed_company_id' => $company, 'reviewed_by' => $reviewer,
        ];
    }

    private function invalid(): array
    {
        return [
            'status' => 'unknown', 'reason_code' => 'request_history_inconsistent',
            'sequence_no' => null, 'reviewed_asset_id' => null,
            'reviewed_company_id' => null, 'reviewed_by' => null,
        ];
    }
}
