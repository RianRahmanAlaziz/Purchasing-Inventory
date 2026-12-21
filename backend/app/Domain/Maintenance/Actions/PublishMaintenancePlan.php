<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenancePlanVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PublishMaintenancePlan
{
    public static function rules(bool $creating): array
    {
        return [
            ...($creating ? ['service_code' => ['required', 'string', 'max:80', 'regex:/\A[a-z][a-z0-9_]*\z/']] : []),
            'service_name' => ['required', 'string', 'max:200'],
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'interval_km' => [$creating ? 'sometimes' : 'present', 'nullable', 'string'],
            'interval_months' => [$creating ? 'sometimes' : 'present', 'nullable', 'integer', 'between:1,65535'],
            'interval_hours' => [$creating ? 'sometimes' : 'present', 'nullable', 'string'],
            'warning_km' => ['sometimes', 'nullable', 'string'],
            'warning_days' => ['sometimes', 'nullable', 'integer', 'between:0,65535'],
            'warning_hours' => ['sometimes', 'nullable', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public function create(int $profileId, array $data, User $actor): MaintenancePlanVersion
    {
        return $this->write($profileId, null, $data, $actor);
    }

    public function publish(int $planId, array $data, User $actor): MaintenancePlanVersion
    {
        $initial = MaintenancePlan::query()->findOrFail($planId);

        return $this->write((int) $initial->vehicle_profile_id, $planId, $data, $actor);
    }

    private function write(int $profileId, ?int $planId, array $data, User $actor): MaintenancePlanVersion
    {
        $initial = MaintenanceVehicleProfile::query()->findOrFail($profileId);
        Gate::forUser($actor)->authorize('manageMaintenancePlans', $initial);
        foreach (['service_code', 'service_name'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $creating = $planId === null;
        $data = OperationalCalendarInput::validate($data, self::rules($creating));

        return DB::transaction(function () use ($initial, $profileId, $planId, $creating, $data, $actor): MaintenancePlanVersion {
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->asset_id);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($profileId);
            if ((int) $profile->asset_id !== (int) $asset->id) {
                throw new ServiceEvidenceConflict('Relasi profil dan aset berubah.');
            }
            $profile->setRelation('asset', $asset);
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('manageMaintenancePlans', $profile);
            if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
                || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
                throw new ServiceEvidenceConflict('Aset atau PT pemilik tidak aktif atau tidak valid.');
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $date = $data['effective_from'];
            if ((int) substr($date, 0, 4) < 1000) {
                throw ValidationException::withMessages(['effective_from' => ['Tanggal efektif di luar rentang yang didukung.']]);
            }
            if ($date <= $at->setTimezone('Asia/Jakarta')->toDateString()) {
                throw new ServiceEvidenceConflict('Tanggal efektif harus setelah hari ini (WIB).');
            }
            $rule = $this->normalize($asset, $profile, $data, $creating);

            if ($creating) {
                if ($profile->maintenancePlans()->where('service_code', $data['service_code'])->lockForUpdate()->first() !== null) {
                    throw new ServiceEvidenceConflict('Kode maintenance plan sudah tersedia pada kendaraan ini.');
                }
                $plan = new MaintenancePlan();
                $plan->vehicle_profile_id = $profile->id;
                $plan->service_code = $data['service_code'];
                $plan->created_by = $fresh->id;
                $plan->created_at = $at;
                $plan->save();
            } else {
                $plan = $profile->maintenancePlans()->lockForUpdate()->findOrFail($planId);
                $last = $plan->versions()->lockForUpdate()->first();
                if ($last === null || $date <= $last->effective_from->toDateString()) {
                    throw new ServiceEvidenceConflict('Tanggal efektif harus setelah versi terakhir.');
                }
                $this->assertNoTightening($last, $rule);
                $cycle = $plan->openCycle()->lockForUpdate()->first();
                if ($cycle !== null) {
                    $pinned = $cycle->version()->sharedLock()->firstOrFail();
                    $this->assertNoTightening($pinned, $rule);
                }
            }
            $version = new MaintenancePlanVersion();
            foreach ($rule as $field => $value) {
                $version->setAttribute($field, $value);
            }
            $version->plan_id = $plan->id;
            $version->effective_from = $date;
            $version->service_name = $data['service_name'];
            $version->published_by = $fresh->id;
            $version->published_at = $at;
            $version->reason = $data['reason'];
            $version->save();

            return $version->refresh();
        }, attempts: 3);
    }

    private function normalize(MaintenanceAsset $asset, MaintenanceVehicleProfile $profile, array $data, bool $creating): array
    {
        $vehicle = $asset->asset_type === 'vehicle';
        $km = $this->decimal($creating && ! array_key_exists('interval_km', $data) && $vehicle ? '10000' : ($data['interval_km'] ?? null), 'interval_km');
        $hours = $this->decimal($data['interval_hours'] ?? null, 'interval_hours');
        $months = $creating && ! array_key_exists('interval_months', $data) && ! $vehicle
            ? 2 : (isset($data['interval_months']) ? (int) $data['interval_months'] : null);

        if ($vehicle && ($km === null || $hours !== null || ! $profile->usesOdometer())) {
            throw ValidationException::withMessages(['interval_km' => ['Kendaraan membutuhkan odometer dan interval KM; kalender opsional, hourmeter tidak digunakan pada plan kendaraan.']]);
        }
        if (! $vehicle && ($months === null || $km !== null || ($hours !== null && ! $profile->usesHourmeter()))) {
            throw ValidationException::withMessages(['interval_months' => ['Alat berat membutuhkan interval kalender; hourmeter opsional sesuai mode, tanpa trigger KM.']]);
        }
        if (($km !== null && (StockDecimal::parse($km) <= 0 || StockDecimal::parse($km) > 10000000))
            || ($hours !== null && StockDecimal::parse($hours) <= 0)) {
            throw ValidationException::withMessages(['interval_km' => ['Interval KM harus positif dan maksimal 10.000; interval jam harus positif.']]);
        }
        $warningKm = $this->decimal(array_key_exists('warning_km', $data) ? $data['warning_km'] : ($km === null ? null : '1000'), 'warning_km');
        $warningHours = $this->decimal($data['warning_hours'] ?? null, 'warning_hours');
        $warningDays = array_key_exists('warning_days', $data)
            ? ($data['warning_days'] === null ? null : (int) $data['warning_days'])
            : ($months === null ? null : 14);
        foreach ([['warning_km', $warningKm, $km], ['warning_hours', $warningHours, $hours]] as [$field, $warning, $interval]) {
            if ($warning !== null && ($interval === null || StockDecimal::parse($warning) >= StockDecimal::parse($interval))) {
                throw ValidationException::withMessages([$field => ['Warning membutuhkan trigger aktif dan harus lebih kecil dari interval.']]);
            }
        }
        // Conservative date-independent lower bound; actual due uses no-overflow months.
        if ($warningDays !== null && ($months === null || $warningDays >= 28 * $months)) {
            throw ValidationException::withMessages(['warning_days' => ['Warning kalender harus kurang dari 28 hari dikali interval bulan.']]);
        }

        return [
            'interval_km' => $km, 'interval_hours' => $hours, 'interval_months' => $months,
            'warning_km' => $warningKm, 'warning_hours' => $warningHours, 'warning_days' => $warningDays,
        ];
    }

    private function decimal(mixed $value, string $field): ?string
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
            throw ValidationException::withMessages([$field => ['Nilai harus string desimal nonnegatif, maksimal tiga desimal.']]);
        }
    }

    private function assertNoTightening(MaintenancePlanVersion $old, array $rule): void
    {
        // Temporary safe gate until effective-dated active-cycle tightening exists.
        // Applies even before the first cycle: a scheduled tighter rule could
        // otherwise become effective while an intervening cycle is open.
        foreach (['interval_km', 'interval_hours', 'interval_months'] as $field) {
            $new = $rule[$field];
            $previous = $old->{$field};
            if ($new !== null && ($previous === null
                || ($field === 'interval_months' ? $new < $previous : StockDecimal::parse($new) < StockDecimal::parse($previous)))) {
                throw new ServiceEvidenceConflict('Pengetatan interval atau trigger baru pada plan existing belum didukung. Target siklus aktif tidak boleh berubah diam-diam.');
            }
        }
    }
}
