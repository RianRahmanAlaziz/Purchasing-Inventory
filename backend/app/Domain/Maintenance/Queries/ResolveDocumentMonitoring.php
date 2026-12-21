<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Read-only evidence resolution; caller owns authorization and report transaction.
 * As-of filters apply to recorded evidence, not historical asset ownership.
 */
final class ResolveDocumentMonitoring
{
    public function __construct(private readonly EvaluateDocumentValidity $evaluate) {}

    public function resolve(MaintenanceVehicleProfile $profile, string $type, CarbonImmutable $asOf): array
    {
        if (! in_array($type, MaintenanceDocumentRequirement::TYPES, true)) {
            throw new \InvalidArgumentException('Jenis dokumen tidak didukung.');
        }
        $req = $profile->documentRequirements()->where('document_type', $type)
            ->where('created_at', '<=', $asOf->utc()->toDateTimeString())->first();

        return $this->resolveSnapshot($profile, $type, $asOf, $req, false);
    }

    /**
     * Report-only batch read. Fetch approved histories as-of, including
     * impossible creation chronology, plus existence flags for other versions.
     * Never reuse these models for write Actions or a different snapshot.
     *
     * @return iterable<array>
     */
    public function resolveBatch(EloquentCollection $profiles, array $types, CarbonImmutable $asOf): iterable
    {
        foreach ($types as $type) {
            if (! in_array($type, MaintenanceDocumentRequirement::TYPES, true)) {
                throw new \InvalidArgumentException('Jenis dokumen tidak didukung.');
            }
        }
        $cutoff = $asOf->utc()->toDateTimeString();
        $approved = static fn ($q) => $q->where('decision', 'approved')->where('decided_at', '<=', $cutoff);
        $visible = static fn ($q) => $q->where('created_at', '<=', $cutoff);
        $profiles->load([
            'asset',
            'documentRequirements' => fn ($q) => $q->whereIn('document_type', $types)
                ->where('created_at', '<=', $cutoff)
                ->withExists([
                    'documentVersions as has_visible_document' => $visible,
                    'documentVersions as has_pending_document' => fn ($q) => $visible($q)
                        ->whereDoesntHave('decision', fn ($decision) => $decision->where('decided_at', '<=', $cutoff)),
                ]),
            'documentRequirements.ruleVersions' => fn ($q) => $q->whereHas('decision', $approved)->with('decision'),
            'documentRequirements.documentVersions' => fn ($q) => $q->whereHas('decision', $approved)->with('decision'),
            'documentRequirements.checks' => fn ($q) => $q->whereHas('decision', $approved)->with('decision'),
        ]);

        foreach ($profiles as $profile) {
            $requirements = $profile->documentRequirements->keyBy('document_type');
            foreach ($types as $type) {
                $req = $requirements->get($type);
                if ($req !== null) {
                    $req->setRelation('vehicleProfile', $profile);
                }
                yield $this->resolveSnapshot($profile, $type, $asOf, $req, true) + [
                    'asset_code' => $profile->asset->asset_code,
                    'asset_name' => $profile->asset->asset_name,
                    'asset_type' => $profile->asset->asset_type,
                ];
            }
        }
    }

    private function resolveSnapshot(MaintenanceVehicleProfile $profile, string $type, CarbonImmutable $asOf,
        ?MaintenanceDocumentRequirement $req, bool $prefetched): array
    {
        $today = $asOf->setTimezone('Asia/Jakarta')->toDateString();
        $out = [
            'vehicle_profile_id' => $profile->id, 'asset_id' => $profile->asset_id,
            'asset_active' => (bool) $profile->asset->is_active,
            'owner_company_id' => $profile->asset->company_id,
            'document_type' => $type, 'requirement_id' => $req?->id,
            'applicability' => 'unknown', 'effective_rule_id' => null, 'check_rule_id' => null,
            'document_version_id' => null, 'future_document_version_id' => null,
            'check_id' => null, 'check_result' => null,
            'as_of_utc' => $asOf->utc()->toIso8601String(),
        ] + $this->evaluate->evaluate(null, null, null, $asOf);
        if ($req === null) {
            return $this->bothUnknown($out, 'requirement_missing');
        }

        // Include approved proposals even when their creation chronology is
        // impossible. Such evidence must fail closed, not silently disappear.
        $rules = ($prefetched ? $req->ruleVersions : $this->approved($req->ruleVersions(), $asOf))
            ->sortBy('effective_from')->values();
        $current = $rules->filter(fn ($rule) => $rule->effective_from->toDateString() <= $today)->last();
        if ($current === null) {
            return $this->bothUnknown($out, 'effective_rule_missing');
        }
        $out['effective_rule_id'] = $current->id;
        $effectiveRules = $rules->filter(fn ($rule) => $rule->effective_from->toDateString() <= $today);
        foreach ($effectiveRules as $rule) {
            if (! $this->trustedRule($rule, $asOf) || $rule->created_at->lessThan($req->created_at)) {
                return $this->bothUnknown($out, 'rule_history_unreliable');
            }
        }
        $out['applicability'] = $current->applicability;
        $ruleData = $current->only(['applicability', 'check_interval_months', 'check_warning_days', 'expiry_warning_days']);
        $out = array_replace($out, $this->evaluate->evaluate($ruleData, null, null, $asOf));
        if ($current->applicability !== 'required') {
            return $out;
        }

        [$doc, $future, $docIssue, $approvedDocs] = $this->selectDocument($req, $asOf, $prefetched);
        $out['document_version_id'] = $doc?->id;
        $out['future_document_version_id'] = $future?->id;
        $out['validity'] = $this->evaluate->evaluate($ruleData, $doc === null ? null : $this->documentData($doc), null, $asOf)['validity'];
        if ($docIssue !== null) {
            $out['validity'] = $this->unknown($docIssue);
        } elseif ($doc === null) {
            $pending = $prefetched ? (bool) $req->has_pending_document
                : $req->documentVersions()->where('created_at', '<=', $asOf->utc()->toDateTimeString())
                ->whereDoesntHave('decision', fn ($q) => $q->where('decided_at', '<=', $asOf->utc()->toDateTimeString()))->exists();
            if ($pending) {
                $out['validity']['reason_code'] = 'document_awaiting_verification';
            } elseif ($prefetched ? (bool) $req->has_visible_document
                : $req->documentVersions()->where('created_at', '<=', $asOf->utc()->toDateTimeString())->exists()) {
                $out['validity']['reason_code'] = 'no_approved_document';
            }
        }

        // Independent latest check; do not skip an approved incomplete or
        // inconsistent observation in favor of an older satisfactory result.
        $checks = ($prefetched ? $req->checks : $this->approved($req->checks(), $asOf))->values();
        $latest = $checks->first();
        if ($latest === null) {
            return $out;
        }
        $out['check_id'] = $latest->id;
        $out['check_result'] = $latest->result;
        $day = $latest->check_date->toDateString();
        $sameDay = $checks->filter(fn ($row) => $row->check_date->toDateString() === $day);
        foreach ($sameDay as $row) {
            if ($row->result !== $latest->result || $row->rule_version_id !== $latest->rule_version_id
                || $row->document_version_id !== $latest->document_version_id) {
                $out['check'] = $this->unknown('conflicting_same_day_checks');

                return $out;
            }
            $pinned = $rules->filter(fn ($rule) => $rule->effective_from->toDateString() <= $day)->last();
            if (! $this->trusted($row, 'checked_by', $asOf)
                || $row->created_at->lessThan($req->created_at)
                || $day > $today || $day > $row->created_at->copy()->setTimezone('Asia/Jakarta')->toDateString()
                || $pinned === null || ! $this->trustedRule($pinned, $asOf)
                || $pinned->applicability !== 'required' || (int) $pinned->id !== (int) $row->rule_version_id) {
                $out['check'] = $this->unknown('check_history_unreliable');

                return $out;
            }
            if ($row->document_version_id !== null) {
                $linked = $approvedDocs->get($row->document_version_id);
                // At date-only precision, same-day approval is acceptable
                // only when it predates recording of the observation.
                if ($linked === null || ! $this->trusted($linked, 'submitted_by', $asOf)
                    || $linked->decision->decided_at->greaterThan($row->created_at)
                    || $linked->decision->decided_at->copy()->setTimezone('Asia/Jakarta')->toDateString() > $day
                    || (int) $linked->owner_company_id !== (int) $out['owner_company_id']) {
                    $out['check'] = $this->unknown('check_document_evidence_unreliable');

                    return $out;
                }
            }
            if ($row->result === 'satisfactory' && $row->document_version_id === null) {
                $out['check'] = $this->unknown('check_document_evidence_unreliable');

                return $out;
            }
        }
        // An intervening approved exemption or unknown applicability breaks
        // continuity; do not reuse a pre-exemption check as a new baseline.
        if ($rules->contains(fn ($rule) => $rule->effective_from->toDateString() > $day
            && $rule->effective_from->toDateString() <= $today && $rule->applicability !== 'required')) {
            $out['check'] = $this->unknown('check_baseline_before_applicability_change');

            return $out;
        }
        // Pin the rule effective on the actual check date. A prospective
        // extension must not move an existing deadline; new rule starts with
        // next verified check. Expiry warning uses current effective rule.
        $pinned = $rules->firstWhere('id', $latest->rule_version_id);
        $out['check_rule_id'] = $pinned->id;
        $out['check'] = $this->evaluate->evaluate(
            $pinned->only(['applicability', 'check_interval_months', 'check_warning_days', 'expiry_warning_days']),
            null, ['check_date' => $day, 'result' => $latest->result], $asOf
        )['check'];

        return $out;
    }

    private function approved($relation, CarbonImmutable $asOf): Collection
    {
        return $relation->whereHas('decision', fn ($q) => $q->where('decision', 'approved')
            ->where('decided_at', '<=', $asOf->utc()->toDateTimeString()))->with('decision')->get();
    }

    private function trusted(Model $row, string $maker, CarbonImmutable $asOf): bool
    {
        $decision = $row->decision;

        return $decision !== null && $decision->decision === 'approved'
            && (int) $decision->{$maker} === (int) $row->{$maker}
            && (int) $decision->decided_by !== (int) $row->{$maker}
            && $row->created_at->lessThanOrEqualTo($decision->decided_at)
            && $decision->decided_at->lessThanOrEqualTo($asOf);
    }

    private function trustedRule(Model $rule, CarbonImmutable $asOf): bool
    {
        return $this->trusted($rule, 'proposed_by', $asOf)
            && $rule->decision->approved_slot === 1
            && $rule->decision->decided_at->copy()->setTimezone('Asia/Jakarta')->toDateString() < $rule->effective_from->toDateString()
            && in_array($rule->applicability, ['required', 'not_required', 'unknown'], true)
            && ($rule->applicability !== 'not_required' || trim((string) $rule->evidence_reference) !== '');
    }

    private function selectDocument(MaintenanceDocumentRequirement $req, CarbonImmutable $asOf, bool $prefetched): array
    {
        $docs = ($prefetched ? $req->documentVersions : $this->approved($req->documentVersions(), $asOf))
            ->sortBy('id')->keyBy('id');
        $current = null;
        $future = null;
        $previous = null;
        $segments = [];
        foreach ($docs as $doc) {
            if (! $this->trusted($doc, 'submitted_by', $asOf)
                || $doc->created_at->lessThan($req->created_at)
                || ($previous === null && ($doc->change_kind !== 'initial' || $doc->previous_version_id !== null))
                || ($previous !== null && ((int) $doc->previous_version_id !== (int) $previous->id
                    || ! in_array($doc->change_kind, ['renewal', 'correction'], true)
                    || $doc->created_at->lessThan($previous->decision->decided_at)
                    || $doc->decision->decided_at->lessThan($previous->decision->decided_at)))) {
                return [null, null, 'document_lineage_unreliable', $docs];
            }
            // Evaluate dates even for future versions. Incomplete or malformed
            // accepted data is not a reason to silently reuse older coverage.
            $assessment = $this->evaluate->evaluate(['applicability' => 'required', 'expiry_warning_days' => 0],
                $this->documentData($doc), null, $asOf)['validity'];
            if ($assessment['status'] === 'unknown') {
                return [$doc, null, $assessment['reason_code'], $docs];
            }
            $start = $doc->valid_from_at_utc !== null
                ? CarbonImmutable::instance($doc->valid_from_at_utc)->utc()
                : CarbonImmutable::createFromFormat('!Y-m-d', $doc->valid_from->toDateString(), 'Asia/Jakarta')->utc();
            if ($previous !== null) {
                $priorStart = $segments[array_key_last($segments)]['start'];
                // Corrections may correct expiry/metadata, but a changed
                // start requires reconciliation, not an implicit new gap.
                if (($doc->change_kind === 'correction' && ! $start->equalTo($priorStart))
                    || ($doc->change_kind === 'renewal' && ! $start->greaterThan($priorStart))) {
                    return [$doc, null, 'document_effective_order_unreliable', $docs];
                }
            }
            if ($doc->change_kind === 'correction') {
                array_pop($segments);
            }
            $segments[] = ['start' => $start, 'doc' => $doc];
            $previous = $doc;
        }
        foreach ($segments as $segment) {
            if ($segment['start']->lessThanOrEqualTo($asOf)) {
                $current = $segment['doc'];
            } elseif ($future === null) {
                $future = $segment['doc'];
            }
        }
        // No predecessor: report a future initial document as not_yet_valid.
        $selected = $current ?? $future;
        if ($selected !== null && (int) $selected->owner_company_id !== (int) $req->vehicleProfile->asset->company_id) {
            return [$selected, $future, 'document_owner_reconciliation_required', $docs];
        }

        return [$selected, $future, null, $docs];
    }

    private function documentData(MaintenanceDocumentVersion $doc): array
    {
        return [
            'valid_from' => $doc->valid_from?->toDateString(), 'expires_on' => $doc->expires_on?->toDateString(),
            'valid_from_at_utc' => $doc->valid_from_at_utc?->copy()->utc()->format('Y-m-d H:i:s'),
            'valid_from_timezone' => $doc->valid_from_timezone,
            'expires_at_utc' => $doc->expires_at_utc?->copy()->utc()->format('Y-m-d H:i:s'),
            'expiry_timezone' => $doc->expiry_timezone,
        ];
    }

    private function unknown(string $reason): array
    {
        return ['status' => 'unknown', 'reason_code' => $reason, 'target_date' => null, 'remaining_days' => null];
    }

    private function bothUnknown(array $out, string $reason): array
    {
        return array_replace($out, ['validity' => $this->unknown($reason), 'check' => $this->unknown($reason)]);
    }
}
