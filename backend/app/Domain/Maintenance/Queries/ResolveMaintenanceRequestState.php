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
        $active = null;
        $conversions = [];
        $terminal = [];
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
                'approved' => ['closed_without_wo', 'cancelled', 'converted_to_work_order'],
                'converted_to_work_order' => ['approved', 'closed'],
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
            if ($state === 'reviewed' && in_array($event->to_status, ['approved', 'rejected'], true)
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
            if ($event->to_status === 'converted_to_work_order') {
                if ($active !== null || $event->work_order_id === null
                    || isset($conversions[(int) $event->work_order_id])
                    || in_array((int) $event->actor_id, [(int) $request->recorded_by, (int) $request->requester_id], true)) {
                    return $this->invalid();
                }
                $active = (int) $event->work_order_id;
                $conversions[$active] = $event;
            } elseif ($state === 'converted_to_work_order') {
                if ($active === null || $event->work_order_id === null || (int) $event->work_order_id !== $active) {
                    return $this->invalid();
                }
                $terminal[$active] = $event;
                $active = null;
            } elseif ($event->work_order_id !== null) {
                return $this->invalid();
            }
            $state = $event->to_status;
            $sequence = $event->sequence_no;
            $last = $event->created_at;
        }

        // Validate every historical WO, not only the current one.
        $orders = $request->workOrders();
        if ($lockForUpdate) {
            $orders->lockForUpdate();
        }
        $linked = $orders->get();
        if ($linked->count() !== count($conversions)) {
            return $this->invalid();
        }
        foreach ($linked as $wo) {
            $id = (int) $wo->id;
            $conversion = $conversions[$id] ?? null;
            $end = $terminal[$id] ?? null;
            if ($conversion === null || $wo->work_type !== 'corrective'
                || (int) $wo->asset_id !== $asset || (int) $wo->company_id !== $company
                || (int) $wo->created_by !== (int) $conversion->actor_id
                || ! $wo->created_at->equalTo($conversion->created_at)
                || $wo->idempotency_key !== $conversion->idempotency_key
                || ! hash_equals($wo->fingerprint, $conversion->fingerprint)) {
                return $this->invalid();
            }
            $woState = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at, $lockForUpdate);
            if ($end === null) {
                if ($active !== $id || $state !== 'converted_to_work_order'
                    || ! in_array($woState['status'], ['draft', 'assigned', 'in_progress', 'completed'], true)) {
                    return $this->invalid();
                }
                continue;
            }
            $expected = $end->to_status === 'closed' ? 'closed' : 'cancelled';
            if ($woState['status'] !== $expected) {
                return $this->invalid();
            }
            $final = $wo->events()->where('sequence_no', $woState['sequence_no']);
            if ($lockForUpdate) {
                $final->lockForUpdate();
            }
            $event = $final->first();
            if ($event === null || $event->event_type !== ($expected === 'closed' ? 'close' : 'cancel')
                || (int) $event->actor_id !== (int) $end->actor_id
                || ! $event->created_at->equalTo($end->created_at)
                || $event->idempotency_key !== $end->idempotency_key
                || $event->reason !== $end->reason
                || ! hash_equals($event->fingerprint, $end->fingerprint)) {
                return $this->invalid();
            }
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
