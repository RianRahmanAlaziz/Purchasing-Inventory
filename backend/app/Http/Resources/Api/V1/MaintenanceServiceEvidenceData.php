<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceServiceCycle;
use App\Domain\Maintenance\Models\MaintenanceServiceDecision;
use App\Domain\Maintenance\Models\MaintenanceServiceRecord;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;

/** Explicit allowlists; never serialize raw fingerprint/key or user models. */
final class MaintenanceServiceEvidenceData
{
    public static function submission(MaintenanceServiceSubmission $row): array
    {
        return [
            'id' => $row->id,
            'plan_id' => $row->plan_id,
            'expected_version_id' => $row->expected_version_id,
            'expected_cycle_id' => $row->expected_cycle_id,
            'service_date' => $row->service_date->toDateString(),
            'source' => $row->source,
            'odometer_reading_id' => $row->odometer_reading_id,
            'odometer_km' => $row->odometer_km,
            'hourmeter_reading_id' => $row->hourmeter_reading_id,
            'hourmeter_hours' => $row->hourmeter_hours,
            'evidence_reference' => $row->evidence_reference,
            'notes' => $row->notes,
            'submitted_by' => $row->submitted_by,
            'created_at' => $row->created_at->toIso8601String(),
            'status' => $row->decision?->decision ?? 'pending',
            'decision' => $row->decision === null ? null : self::decision($row->decision),
        ];
    }

    public static function decision(MaintenanceServiceDecision $row): array
    {
        return [
            'id' => $row->id,
            'plan_id' => $row->plan_id,
            'submission_id' => $row->submission_id,
            'decision' => $row->decision,
            'decided_by' => $row->decided_by,
            'decided_at' => $row->decided_at->toIso8601String(),
            'reason' => $row->reason,
            'service_record_id' => $row->service_record_id,
            'successor_cycle_id' => $row->successor_cycle_id,
            'previous_due' => $row->previous_due,
        ];
    }

    public static function record(MaintenanceServiceRecord $row): array
    {
        return [
            'id' => $row->id,
            'plan_id' => $row->plan_id,
            'service_date' => $row->service_date->toDateString(),
            'source' => $row->source,
            'odometer_reading_id' => $row->odometer_reading_id,
            'odometer_km' => $row->odometer_km,
            'hourmeter_reading_id' => $row->hourmeter_reading_id,
            'hourmeter_hours' => $row->hourmeter_hours,
            'evidence_reference' => $row->evidence_reference,
            'notes' => $row->notes,
            'recorded_by' => $row->recorded_by,
            'verified_by' => $row->verified_by,
            'verified_at' => $row->verified_at->toIso8601String(),
            'created_at' => $row->created_at->toIso8601String(),
            'decision' => $row->decision === null ? null : self::decision($row->decision),
        ];
    }

    public static function cycle(MaintenanceServiceCycle $row): array
    {
        return [
            'id' => $row->id,
            'plan_id' => $row->plan_id,
            'plan_version_id' => $row->plan_version_id,
            'baseline_service_id' => $row->baseline_service_id,
            'closing_service_id' => $row->closing_service_id,
            'status' => $row->open_slot === 1 ? 'open' : 'closed',
            'opened_at' => $row->opened_at->toIso8601String(),
            'closed_at' => $row->closed_at?->toIso8601String(),
        ];
    }
}
