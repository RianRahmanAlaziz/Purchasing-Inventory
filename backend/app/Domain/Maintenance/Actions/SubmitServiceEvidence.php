<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SubmitServiceEvidence
{
    public static function rules(): array
    {
        return [
            'expected_version_id' => ['required', 'integer', 'min:1'],
            'expected_cycle_id' => ['present', 'nullable', 'integer', 'min:1'],
            'service_date' => ['required', 'string', 'date_format:Y-m-d'],
            'source' => ['required', 'string', 'in:historical_service,commissioning,verified_service'],
            'odometer_reading_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'odometer_km' => ['sometimes', 'nullable', 'string'],
            'hourmeter_reading_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'hourmeter_hours' => ['sometimes', 'nullable', 'string'],
            'evidence_reference' => ['required', 'string', 'max:1000'],
            'notes' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /** @return array{row:MaintenanceServiceSubmission,replayed:bool} */
    public function submit(int $planId, array $data, User $actor): array
    {
        $initial = MaintenancePlan::query()->with('vehicleProfile')->findOrFail($planId);
        Gate::forUser($actor)->authorize('submitServiceEvidence', $initial->vehicleProfile);

        foreach (['evidence_reference', 'notes'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $data = OperationalCalendarInput::validate($data, self::rules());
        if ((int) substr($data['service_date'], 0, 4) < 1000) {
            throw ValidationException::withMessages(['service_date' => ['Tanggal servis di luar rentang yang didukung.']]);
        }

        // Stable canonical payload, independent of field order or omitted optional nulls.
        $payload = [
            'expected_version_id' => (int) $data['expected_version_id'],
            'expected_cycle_id' => $this->nullableId($data['expected_cycle_id']),
            'service_date' => $data['service_date'],
            'source' => $data['source'],
            'odometer_reading_id' => $this->nullableId($data['odometer_reading_id'] ?? null),
            'odometer_km' => $this->meterValue($data['odometer_km'] ?? null, 'odometer_km'),
            'hourmeter_reading_id' => $this->nullableId($data['hourmeter_reading_id'] ?? null),
            'hourmeter_hours' => $this->meterValue($data['hourmeter_hours'] ?? null, 'hourmeter_hours'),
            'evidence_reference' => $data['evidence_reference'],
            'notes' => $data['notes'],
        ];
        $key = strtolower($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([(int) $actor->id, $planId, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $write = function () use ($initial, $planId, $actor, $payload, $key, $fingerprint): array {
            // Shared lock order with R1 meter correction and future verification.
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->vehicleProfile->asset_id);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->vehicle_profile_id);
            $plan = MaintenancePlan::query()->lockForUpdate()->findOrFail($planId);
            if ((int) $profile->asset_id !== (int) $asset->id || (int) $plan->vehicle_profile_id !== (int) $profile->id) {
                throw new ServiceEvidenceConflict('Relasi plan dan aset berubah.');
            }
            $profile->setRelation('asset', $asset);
            $freshActor = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($freshActor)->authorize('submitServiceEvidence', $profile);

            $existing = MaintenanceServiceSubmission::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->submitted_by !== (int) $freshActor->id || (int) $existing->plan_id !== $planId
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new ServiceEvidenceConflict('Idempotency key sudah digunakan untuk pengajuan berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }

            if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
                || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
                throw new ServiceEvidenceConflict('Aset atau PT pemilik tidak aktif atau tidak valid.');
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $today = $at->setTimezone('Asia/Jakarta')->toDateString();
            if ($payload['service_date'] > $today) {
                throw ValidationException::withMessages(['service_date' => ['Tanggal servis tidak boleh berada di masa depan.']]);
            }
            $version = $plan->versions()->where('effective_from', '<=', $today)
                ->where('published_at', '<=', $at->toDateTimeString())->sharedLock()->first();
            $cycle = $plan->openCycle()->lockForUpdate()->first();
            if ($version === null || (int) $version->id !== $payload['expected_version_id']
                || ($cycle === null ? null : (int) $cycle->id) !== $payload['expected_cycle_id']) {
                throw new ServiceEvidenceConflict('Versi plan atau siklus aktif berubah. Muat ulang.');
            }
            if (($version->interval_km !== null && ! $profile->usesOdometer())
                || ($version->interval_hours !== null && ! $profile->usesHourmeter())) {
                throw new ServiceEvidenceConflict('Mode meter tidak sesuai dengan versi plan.');
            }

            if ($cycle !== null) {
                $baseline = $cycle->baseline()->sharedLock()->firstOrFail();
                if ($payload['source'] !== 'verified_service'
                    || $payload['service_date'] <= $baseline->service_date->toDateString()) {
                    throw new ServiceEvidenceConflict('Siklus aktif membutuhkan bukti servis baru setelah tanggal baseline.');
                }
                foreach (['odometer_km', 'hourmeter_hours'] as $field) {
                    if ($baseline->{$field} !== null && $payload[$field] !== null
                        && StockDecimal::parse($payload[$field]) < StockDecimal::parse((string) $baseline->{$field})) {
                        throw new ServiceEvidenceConflict('Meter lebih rendah dari baseline. Penggantian atau reset meter memerlukan rekonsiliasi.');
                    }
                }
            } elseif ($plan->serviceCycles()->sharedLock()->first(['id']) !== null
                || $plan->serviceRecords()->sharedLock()->first(['id']) !== null) {
                throw new ServiceEvidenceConflict('Histori plan tidak konsisten: siklus aktif tidak tersedia.');
            }

            $this->assertMeter($profile, 'odometer_km', $payload['odometer_reading_id'], $payload['odometer_km'], $payload['service_date'], $at);
            $this->assertMeter($profile, 'hourmeter_hours', $payload['hourmeter_reading_id'], $payload['hourmeter_hours'], $payload['service_date'], $at);

            $row = new MaintenanceServiceSubmission();
            foreach ($payload as $field => $value) {
                $row->setAttribute($field, $value);
            }
            $row->plan_id = $plan->id;
            $row->submitted_by = $freshActor->id;
            $row->created_at = $at;
            $row->idempotency_key = $key;
            $row->fingerprint = $fingerprint;
            $row->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        };

        try {
            return DB::transaction($write, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062 || ! str_contains($exception->getMessage(), 'maint_sub_idem_uq')) {
                throw $exception;
            }

            return DB::transaction($write, attempts: 3);
        }
    }

    private function nullableId(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function meterValue(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Expected decimal string.');
            }

            return StockDecimal::format(StockDecimal::parse($value));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => ['Nilai meter harus string desimal nonnegatif dengan maksimal tiga desimal.']]);
        }
    }

    private function assertMeter(MaintenanceVehicleProfile $profile, string $type, ?int $id, ?string $value, string $date, CarbonImmutable $at): void
    {
        if ($id === null && $value === null) {
            return; // Missing evidence is explicit; B2 must review completeness.
        }
        if (($type === 'odometer_km' && ! $profile->usesOdometer())
            || ($type === 'hourmeter_hours' && ! $profile->usesHourmeter())) {
            throw ValidationException::withMessages([$type => ['Jenis meter tidak sesuai dengan mode kendaraan.']]);
        }
        if ($id === null) {
            return; // Documentary candidate snapshot, not a verified reading.
        }
        $reading = MaintenanceMeterReading::query()->where('vehicle_profile_id', $profile->id)
            ->where('meter_type', $type)->sharedLock()->find($id);
        if ($reading === null || $value === null || $value !== (string) $reading->reading_value) {
            throw ValidationException::withMessages([$type => ['Referensi meter tidak sesuai dengan kendaraan, jenis atau nilai snapshot.']]);
        }
        $measured = CarbonImmutable::parse($reading->getRawOriginal('measured_at'), 'UTC');
        $created = $reading->getRawOriginal('created_at');
        $corrected = $reading->getRawOriginal('corrected_at');
        if ($measured->greaterThan($at) || $measured->setTimezone('Asia/Jakarta')->toDateString() !== $date
            || $created === null || CarbonImmutable::parse($created, 'UTC')->lessThan($measured)
            || CarbonImmutable::parse($created, 'UTC')->greaterThan($at)
            || ($corrected !== null && CarbonImmutable::parse($corrected, 'UTC')->greaterThan($at))) {
            throw ValidationException::withMessages([$type => ['Tanggal atau histori pembacaan meter tidak valid untuk bukti servis.']]);
        }
    }
}
