<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenancePlanVersion;
use App\Domain\Maintenance\Models\MaintenanceServiceCycle;
use App\Domain\Maintenance\Models\MaintenanceServiceDecision;
use App\Domain\Maintenance\Models\MaintenanceServiceRecord;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\EvaluateServiceDue;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DecideServiceEvidence
{
    public function __construct(private readonly EvaluateServiceDue $evaluate) {}

    public static function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }

    /** @return array{row:MaintenanceServiceDecision,replayed:bool} */
    public function decide(int $submissionId, bool $approve, array $data, User $actor): array
    {
        $initial = MaintenanceServiceSubmission::query()->with('plan.vehicleProfile')->findOrFail($submissionId);
        Gate::forUser($actor)->authorize('decideServiceEvidence', $initial->plan->vehicleProfile);
        $data = OperationalCalendarInput::validate($data, self::rules());
        $decision = $approve ? 'approved' : 'rejected';

        return DB::transaction(function () use ($initial, $submissionId, $approve, $actor, $decision, $data): array {
            // Same parent lock order as submission and R1 meter mutation.
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->plan->vehicleProfile->asset_id);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->plan->vehicle_profile_id);
            $plan = MaintenancePlan::query()->lockForUpdate()->findOrFail($initial->plan_id);
            $submission = MaintenanceServiceSubmission::query()->where('plan_id', $plan->id)->lockForUpdate()->findOrFail($submissionId);
            if ((int) $profile->asset_id !== (int) $asset->id || (int) $plan->vehicle_profile_id !== (int) $profile->id) {
                throw new ServiceEvidenceConflict('Relasi plan dan aset berubah.');
            }
            $profile->setRelation('asset', $asset);
            $verifier = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($verifier)->authorize('decideServiceEvidence', $profile);
            if ((int) $submission->submitted_by === (int) $verifier->id) {
                throw new AuthorizationException('Pengaju tidak boleh memverifikasi pengajuannya sendiri.');
            }

            // One immutable final decision is the natural idempotency key.
            $existing = $submission->decision()->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->decided_by !== (int) $verifier->id || $existing->decision !== $decision
                    || $existing->reason !== $data['reason']) {
                    throw new ServiceEvidenceConflict('Pengajuan sudah memiliki keputusan final yang berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($submission->created_at->greaterThan($at)) {
                throw new ServiceEvidenceConflict('Waktu pengajuan belum valid.');
            }

            $record = null;
            $successor = null;
            $previousDue = null;
            if ($approve) {
                if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
                    || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
                    throw new ServiceEvidenceConflict('Aset atau PT pemilik tidak aktif atau tidak valid.');
                }
                $today = $at->setTimezone('Asia/Jakarta')->toDateString();
                $date = $submission->service_date->toDateString();
                if ($date > $today) {
                    throw new ServiceEvidenceConflict('Tanggal servis berada di masa depan.');
                }
                $version = $plan->versions()->where('effective_from', '<=', $today)
                    ->where('published_at', '<=', $at->toDateTimeString())->sharedLock()->first();
                $cycle = $plan->openCycle()->lockForUpdate()->first();
                if ($version === null || (int) $version->id !== (int) $submission->expected_version_id
                    || ($cycle === null ? null : (int) $cycle->id) !== ($submission->expected_cycle_id === null ? null : (int) $submission->expected_cycle_id)) {
                    throw new ServiceEvidenceConflict('Versi atau siklus berubah setelah pengajuan. Ajukan bukti baru.');
                }
                if ($submission->source === 'commissioning') {
                    throw new ServiceEvidenceConflict('Kebijakan baseline commissioning belum disahkan.');
                }

                $baseline = null;
                $oldVersion = null;
                if ($cycle !== null) {
                    $baseline = $cycle->baseline()->sharedLock()->firstOrFail();
                    $oldVersion = $cycle->version()->sharedLock()->firstOrFail();
                    if ($submission->source !== 'verified_service' || $date <= $baseline->service_date->toDateString()
                        || $cycle->opened_at->greaterThan($at)) {
                        throw new ServiceEvidenceConflict('Bukti bukan servis baru yang dapat menutup siklus aktif.');
                    }
                } elseif ($plan->serviceCycles()->sharedLock()->first(['id']) !== null
                    || $plan->serviceRecords()->sharedLock()->first(['id']) !== null) {
                    throw new ServiceEvidenceConflict('Histori plan tidak konsisten: siklus aktif tidak tersedia.');
                }

                $this->assertEvidence($profile, $submission, $version, $oldVersion, $baseline, $at);
                if ($baseline !== null && $oldVersion !== null) {
                    $previousDue = [
                        'cycle_id' => (int) $cycle->id,
                        'plan_version_id' => (int) $oldVersion->id,
                        'basis' => 'verified_service_snapshot_on_actual_service_date',
                        'assessment' => $this->evaluate->evaluate(
                            $this->rule($oldVersion), $this->baseline($baseline),
                            $this->meterValues($submission),
                            CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta'),
                        ),
                    ];
                }

                $record = new MaintenanceServiceRecord();
                foreach (['service_date', 'source', 'odometer_reading_id', 'odometer_km', 'hourmeter_reading_id', 'hourmeter_hours', 'evidence_reference', 'notes'] as $field) {
                    $record->setAttribute($field, $submission->getAttribute($field));
                }
                $record->plan_id = $plan->id;
                $record->recorded_by = $submission->submitted_by;
                $record->verified_by = $verifier->id;
                $record->verified_at = $at;
                $record->created_at = $at;
                $record->save();

                if ($cycle !== null) {
                    $cycle->open_slot = null;
                    $cycle->closing_service_id = $record->id;
                    $cycle->closed_at = $at;
                    $cycle->save();
                }

                $successor = new MaintenanceServiceCycle();
                $successor->plan_id = $plan->id;
                $successor->plan_version_id = $version->id;
                $successor->baseline_service_id = $record->id;
                $successor->open_slot = 1;
                $successor->opened_at = $at;
                $successor->save();
            }

            // Rejection may finalize stale evidence without changing any cycle.
            $row = new MaintenanceServiceDecision();
            $row->plan_id = $plan->id;
            $row->submission_id = $submission->id;
            $row->decision = $decision;
            $row->decided_by = $verifier->id;
            $row->decided_at = $at;
            $row->reason = $data['reason'];
            $row->service_record_id = $record?->id;
            $row->successor_cycle_id = $successor?->id;
            $row->previous_due = $previousDue;
            $row->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    private function assertEvidence(MaintenanceVehicleProfile $profile, MaintenanceServiceSubmission $submission, MaintenancePlanVersion $version, ?MaintenancePlanVersion $oldVersion, ?MaintenanceServiceRecord $baseline, CarbonImmutable $at): void
    {
        $date = $submission->service_date->toDateString();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta');
        foreach ([
            ['odometer_km', 'odometer_reading_id', 'interval_km', $profile->usesOdometer()],
            ['hourmeter_hours', 'hourmeter_reading_id', 'interval_hours', $profile->usesHourmeter()],
        ] as [$field, $idField, $interval, $supported]) {
            $required = $version->{$interval} !== null || $oldVersion?->{$interval} !== null;
            $value = $submission->{$field};
            if ((! $supported && ($required || $value !== null || $submission->{$idField} !== null))
                || ($value === null && ($submission->{$idField} !== null || ($baseline !== null && ($required || $baseline->{$field} !== null))))) {
                throw new ServiceEvidenceConflict('Bukti meter tidak lengkap atau mode meter tidak sesuai. Siklus tidak direset.');
            }
            if ($baseline !== null && $baseline->{$idField} !== null) {
                $linked = MaintenanceMeterReading::query()->where('vehicle_profile_id', $profile->id)
                    ->where('meter_type', $field)->sharedLock()->find($baseline->{$idField});
                if ($linked === null || (string) $linked->reading_value !== $baseline->{$field}) {
                    throw new ServiceEvidenceConflict('Snapshot baseline berbeda dari pembacaan meter. Rekonsiliasi diperlukan.');
                }
            }
            if ($value === null) {
                continue; // Initial incomplete baseline remains unknown in the due evaluator.
            }
            $milli = StockDecimal::parse($value);
            if ($baseline !== null && $baseline->{$field} !== null && $milli < StockDecimal::parse($baseline->{$field})) {
                throw new ServiceEvidenceConflict('Meter lebih rendah dari baseline. Rekonsiliasi diperlukan.');
            }

            $query = MaintenanceMeterReading::query()->where('vehicle_profile_id', $profile->id)->where('meter_type', $field);
            if ($submission->{$idField} !== null) {
                $reading = (clone $query)->sharedLock()->find($submission->{$idField});
                if ($reading === null || (string) $reading->reading_value !== $value
                    || ! $this->reliable($reading, $at)
                    || $reading->measured_at->copy()->setTimezone('Asia/Jakarta')->toDateString() !== $date
                    || ($reading->corrected_at !== null && $reading->corrected_at->greaterThan($submission->created_at))) {
                    throw new ServiceEvidenceConflict('Pembacaan meter berubah atau tidak valid sejak pengajuan.');
                }
            }

            // Date-only service evidence: compare readings strictly outside the
            // service's local day, not arbitrary same-day timestamps.
            $before = (clone $query)->where('measured_at', '<', $start->utc()->toDateTimeString())
                ->orderByDesc('measured_at')->sharedLock()->first();
            $after = (clone $query)->where('measured_at', '>=', $start->addDay()->utc()->toDateTimeString())
                ->where('measured_at', '<=', $at->toDateTimeString())
                ->orderBy('measured_at')->sharedLock()->first();
            if (($before !== null && (! $this->reliable($before, $at) || $milli < StockDecimal::parse((string) $before->reading_value)))
                || ($after !== null && (! $this->reliable($after, $at) || $milli > StockDecimal::parse((string) $after->reading_value)))) {
                throw new ServiceEvidenceConflict('Snapshot servis bertentangan dengan histori meter.');
            }
        }
    }

    private function reliable(MaintenanceMeterReading $reading, CarbonImmutable $at): bool
    {
        return $reading->created_at !== null
            && $reading->measured_at->lessThanOrEqualTo($at)
            && $reading->created_at->greaterThanOrEqualTo($reading->measured_at)
            && $reading->created_at->lessThanOrEqualTo($at)
            && ($reading->corrected_at === null || $reading->corrected_at->lessThanOrEqualTo($at));
    }

    private function rule(MaintenancePlanVersion $version): array
    {
        return $version->only(['interval_km', 'interval_hours', 'interval_months', 'warning_km', 'warning_hours', 'warning_days']);
    }

    private function baseline(MaintenanceServiceRecord $record): array
    {
        return ['service_date' => $record->service_date->toDateString(), ...$this->meterValues($record)];
    }

    private function meterValues(MaintenanceServiceRecord|MaintenanceServiceSubmission $row): array
    {
        return $row->only(['odometer_km', 'hourmeter_hours']);
    }
}
