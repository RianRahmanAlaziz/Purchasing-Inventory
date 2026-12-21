<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheckDecision;

/** Explicit allowlists. Lists omit free text and document identity; no raw models or storage secrets. */
final class MaintenanceDocumentWorkflowData
{
    public static function requirement(MaintenanceDocumentRequirement $row): array
    {
        return [
            'id' => $row->id, 'vehicle_profile_id' => $row->vehicle_profile_id,
            'document_type' => $row->document_type, 'created_by' => $row->created_by,
            'created_at' => $row->created_at->toIso8601String(),
        ];
    }

    public static function rule(MaintenanceDocumentRuleVersion $row, bool $detail = false): array
    {
        return [
            'id' => $row->id, 'requirement_id' => $row->requirement_id,
            'effective_from' => $row->effective_from->toDateString(),
            'applicability' => $row->applicability, 'check_interval_months' => $row->check_interval_months,
            'check_warning_days' => $row->check_warning_days, 'expiry_warning_days' => $row->expiry_warning_days,
            'proposed_by' => $row->proposed_by, 'created_at' => $row->created_at->toIso8601String(),
            'status' => $row->decision?->decision ?? 'pending',
            'decision' => $row->decision === null ? null : self::decision($row->decision, $detail),
        ] + ($detail ? ['reason' => $row->reason, 'evidence_reference' => $row->evidence_reference] : []);
    }

    public static function version(MaintenanceDocumentVersion $row, bool $detail = false): array
    {
        return [
            'id' => $row->id, 'requirement_id' => $row->requirement_id,
            'change_kind' => $row->change_kind, 'previous_version_id' => $row->previous_version_id,
            'owner_company_id' => $row->owner_company_id, 'issued_on' => $row->issued_on?->toDateString(),
            'valid_from' => $row->valid_from?->toDateString(), 'expires_on' => $row->expires_on?->toDateString(),
            'valid_from_at_utc' => $row->valid_from_at_utc?->copy()->utc()->toIso8601String(),
            'valid_from_timezone' => $row->valid_from_timezone,
            'expires_at_utc' => $row->expires_at_utc?->copy()->utc()->toIso8601String(),
            'expiry_timezone' => $row->expiry_timezone,
            'submitted_by' => $row->submitted_by, 'created_at' => $row->created_at->toIso8601String(),
            'status' => $row->decision?->decision ?? 'pending',
            'decision' => $row->decision === null ? null : self::decision($row->decision, $detail),
            'file' => $row->file === null ? null : [
                'id' => $row->file->id, 'mime_type' => $row->file->mime_type,
                'size_bytes' => $row->file->size_bytes, 'uploaded_by' => $row->file->uploaded_by,
                'created_at' => $row->file->created_at->toIso8601String(),
            ],
        ] + ($detail ? [
            'document_holder_name' => $row->document_holder_name, 'document_number' => $row->document_number,
            'evidence_reference' => $row->evidence_reference, 'notes' => $row->notes,
        ] : []);
    }

    public static function check(MaintenanceDocumentCheck $row, bool $detail = false): array
    {
        return [
            'id' => $row->id, 'requirement_id' => $row->requirement_id,
            'rule_version_id' => $row->rule_version_id, 'document_version_id' => $row->document_version_id,
            'check_date' => $row->check_date->toDateString(), 'result' => $row->result,
            'checked_by' => $row->checked_by, 'created_at' => $row->created_at->toIso8601String(),
            'status' => $row->decision?->decision ?? 'pending',
            'decision' => $row->decision === null ? null : self::decision($row->decision, $detail),
        ] + ($detail ? ['evidence_reference' => $row->evidence_reference, 'notes' => $row->notes] : []);
    }

    public static function decision(MaintenanceDocumentRuleDecision|MaintenanceDocumentDecision|MaintenanceDocumentCheckDecision $row, bool $detail = true): array
    {
        $identity = match (true) {
            $row instanceof MaintenanceDocumentRuleDecision => ['rule_version_id' => $row->rule_version_id,
                'proposed_by' => $row->proposed_by, 'effective_from' => $row->effective_from->toDateString()],
            $row instanceof MaintenanceDocumentDecision => ['document_version_id' => $row->document_version_id,
                'submitted_by' => $row->submitted_by],
            $row instanceof MaintenanceDocumentCheckDecision => ['check_id' => $row->check_id, 'checked_by' => $row->checked_by],
        };

        return [
            'id' => $row->id, 'requirement_id' => $row->requirement_id,
            'decision' => $row->decision, 'decided_by' => $row->decided_by,
            'decided_at' => $row->decided_at->toIso8601String(),
        ] + $identity + ($detail ? ['reason' => $row->reason] : []);
    }
}
