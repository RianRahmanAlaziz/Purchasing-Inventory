<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;

/**
 * Pure projection of trusted resolver snapshots, not a dispatch decision.
 *
 * Callers must obtain current, authorized evidence from the server-side
 * resolvers. Do not accept this snapshot from an HTTP client. No I/O,
 * recipients, channel, cadence, persistence, or notification delivery.
 */
final class ProjectPreventiveReminderSignals
{
    private const SERVICE_STAGES = ['due_soon', 'due', 'overdue'];
    private const VALIDITY_STAGES = ['expiring_soon', 'expires_today', 'expired'];

    /** One signal per service cycle/aggregate stage, not one per meter. */
    public function service(array $snapshot): ?array
    {
        if (! $this->eligible($snapshot)) {
            return null;
        }
        $stage = $snapshot['status'] ?? null;
        if (! in_array($stage, self::SERVICE_STAGES, true)
            || ! $this->positiveId($snapshot['plan_id'] ?? null)
            || ! $this->positiveId($snapshot['cycle_id'] ?? null)
            || ! $this->positiveId($snapshot['pinned_version_id'] ?? null)
            || ! $this->positiveId($snapshot['baseline_service_id'] ?? null)) {
            return null;
        }

        $triggers = [];
        foreach (['odometer_km', 'hourmeter_hours', 'calendar'] as $type) {
            $trigger = $snapshot['triggers'][$type] ?? null;
            if (! is_array($trigger) || ($trigger['status'] ?? null) !== $stage) {
                continue;
            }
            $target = $trigger['target'] ?? null;
            $current = $trigger['current'] ?? null;
            if ($type === 'calendar' ? (! $this->date($target) || ! $this->date($current))
                : (! $this->decimal($target) || ! $this->decimal($current))) {
                continue;
            }
            $triggers[$type] = ['target' => $target, 'current' => $current];
        }
        // Require at least one matching proven trigger. Preserve aggregate
        // precedence from EvaluateServiceDue, including unknown suppression.
        if ($triggers === []) {
            return null;
        }

        return $this->signal($snapshot, 'service', $snapshot['plan_id'], $snapshot['cycle_id'], $stage, [
            'pinned_version_id' => $snapshot['pinned_version_id'],
            'baseline_service_id' => $snapshot['baseline_service_id'],
            'triggers' => $triggers,
        ]);
    }

    /** Expiry and periodic check remain independent, even for the same slot. */
    public function documents(array $snapshot): array
    {
        if (! $this->eligible($snapshot) || ($snapshot['applicability'] ?? null) !== 'required'
            || ! in_array($snapshot['document_type'] ?? null, MaintenanceDocumentRequirement::TYPES, true)
            || ! $this->positiveId($snapshot['requirement_id'] ?? null)
            || ! $this->positiveId($snapshot['effective_rule_id'] ?? null)) {
            return [];
        }

        $signals = [];
        $validity = $snapshot['validity'] ?? [];
        $stage = $validity['status'] ?? null;
        if (in_array($stage, self::VALIDITY_STAGES, true)
            && $this->positiveId($snapshot['document_version_id'] ?? null)
            && $this->date($validity['target_date'] ?? null)) {
            $signals[] = $this->signal($snapshot, 'document_expiry', $snapshot['requirement_id'],
                $snapshot['document_version_id'], $stage, [
                    'document_type' => $snapshot['document_type'],
                    'effective_rule_id' => $snapshot['effective_rule_id'],
                    'target_date' => $validity['target_date'],
                ]);
        }

        $check = $snapshot['check'] ?? [];
        $stage = $check['status'] ?? null;
        if (in_array($stage, self::SERVICE_STAGES, true)
            && $this->positiveId($snapshot['check_id'] ?? null)
            && $this->positiveId($snapshot['check_rule_id'] ?? null)
            && in_array($snapshot['check_result'] ?? null, ['satisfactory', 'issues_found'], true)
            && $this->date($check['target_date'] ?? null)) {
            $signals[] = $this->signal($snapshot, 'document_check', $snapshot['requirement_id'],
                $snapshot['check_id'], $stage, [
                    'document_type' => $snapshot['document_type'],
                    'check_rule_id' => $snapshot['check_rule_id'],
                    'check_result' => $snapshot['check_result'],
                    'target_date' => $check['target_date'],
                ]);
        }

        return $signals;
    }

    private function eligible(array $snapshot): bool
    {
        return ($snapshot['asset_active'] ?? null) === true
            && $this->positiveId($snapshot['asset_id'] ?? null)
            && $this->positiveId($snapshot['vehicle_profile_id'] ?? null)
            && $this->positiveId($snapshot['owner_company_id'] ?? null)
            && $this->date($snapshot['as_of_date'] ?? null);
    }

    private function signal(array $snapshot, string $kind, int $subject, int $baseline, string $stage, array $details): array
    {
        // Stable semantic identity, independent of scan time, reading value,
        // warning threshold, recipient, transport, or delivery attempt.
        // A new owner, lifecycle or stage intentionally has a new identity.
        $identity = [
            'preventive-reminder:v1', $kind, $snapshot['owner_company_id'],
            $snapshot['asset_id'], $snapshot['vehicle_profile_id'], $subject, $baseline, $stage,
        ];

        return [
            'signal_key' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            'kind' => $kind, 'stage' => $stage,
            'owner_company_id' => $snapshot['owner_company_id'],
            'asset_id' => $snapshot['asset_id'],
            'vehicle_profile_id' => $snapshot['vehicle_profile_id'],
            'subject_id' => $subject, 'baseline_id' => $baseline,
            'as_of_date' => $snapshot['as_of_date'],
            'details' => $details,
        ];
    }

    private function positiveId(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1
            && (int) $parts[1] >= 1000 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function decimal(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{1,15}\.[0-9]{3}\z/', $value) === 1;
    }
}
