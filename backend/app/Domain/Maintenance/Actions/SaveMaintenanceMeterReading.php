<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Exceptions\MeterReadingConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceMeterReadingEvent;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SaveMaintenanceMeterReading
{
    public function record(int $profileId, array $data, User $actor): MaintenanceMeterReading
    {
        $value = $this->normalizeValue($data['reading_value'] ?? null, 'reading_value');
        $at = $this->measurementTime($data['measured_at'] ?? null);
        $type = (string) ($data['meter_type'] ?? '');

        try {
            return DB::transaction(function () use ($profileId, $data, $actor, $type, $value, $at): MaintenanceMeterReading {
                $profile = $this->lockProfile($profileId, $actor, 'recordMeter');
                $this->assertMode($profile, $type);

                if (MaintenanceMeterReading::query()
                    ->where('vehicle_profile_id', $profile->id)->where('meter_type', $type)
                    ->where('measured_at', $at)->lockForUpdate()->first(['id']) !== null) {
                    throw new MeterReadingConflict('Pembacaan meter pada waktu tersebut sudah tersedia.');
                }

                $this->assertChronology($profile, $type, $at, $value);

                $reading = new MaintenanceMeterReading();
                $reading->vehicle_profile_id = $profile->id;
                $reading->meter_type = $type;
                $reading->reading_value = $value;
                $reading->measured_at = $at;
                $reading->source = 'manual';
                $reading->notes = $data['notes'] ?? null;
                $reading->recorded_by = $actor->id;
                $reading->save();

                $this->audit($reading, $actor, 'recorded', null, $value, null);

                return $reading->refresh()->load('events');
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new MeterReadingConflict('Pembacaan meter pada waktu tersebut sudah tersedia.', previous: $exception);
            }

            throw $exception;
        }
    }

    public function correct(int $profileId, int $readingId, array $data, User $actor): MaintenanceMeterReading
    {
        $value = $this->normalizeValue($data['reading_value'] ?? null, 'reading_value');
        $expected = $this->normalizeValue($data['expected_reading_value'] ?? null, 'expected_reading_value');
        $reason = $data['reason'] ?? null;
        if (! is_string($reason) || mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => ['Alasan koreksi harus 10 sampai 1000 karakter.']]);
        }

        return DB::transaction(function () use ($profileId, $readingId, $actor, $value, $expected, $reason): MaintenanceMeterReading {
            $profile = $this->lockProfile($profileId, $actor, 'correctMeter');
            $reading = MaintenanceMeterReading::query()
                ->where('vehicle_profile_id', $profile->id)
                ->lockForUpdate()->findOrFail($readingId);

            $this->assertMode($profile, $reading->meter_type);
            $previous = (string) $reading->reading_value;
            if ($previous !== $expected) {
                throw new MeterReadingConflict('Nilai meter sudah berubah. Muat ulang sebelum melakukan koreksi.');
            }

            if ($previous === $value) {
                return $reading->load('events');
            }

            $this->assertChronology(
                $profile, $reading->meter_type,
                $reading->measured_at->format('Y-m-d H:i:s'), $value
            );

            $reading->reading_value = $value;
            $reading->corrected_by = $actor->id;
            $reading->corrected_at = now();
            $reading->save();

            $this->audit($reading, $actor, 'corrected', $previous, $value, trim($reason));

            return $reading->refresh()->load('events');
        }, attempts: 3);
    }

    private function lockProfile(int $profileId, User $actor, string $ability): MaintenanceVehicleProfile
    {
        $assetId = DB::table('maintenance_vehicle_profiles')->where('id', $profileId)->value('asset_id');
        abort_if($assetId === null, 404);

        // Same parent order as SaveMaintenanceVehicleProfile.
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail((int) $assetId);
        $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($profileId);

        if ((int) $profile->asset_id !== (int) $asset->id) {
            throw new MeterReadingConflict('Relasi kendaraan dan aset berubah.');
        }

        Gate::forUser($actor)->authorize($ability, $profile);

        if (! $asset->is_active || ! in_array($asset->asset_type, ['vehicle', 'heavy_equipment'], true)
            || Company::query()->whereKey($asset->company_id)->sharedLock()->first(['id']) === null) {
            throw new MeterReadingConflict('Aset kendaraan atau PT pemilik tidak aktif atau tidak valid.');
        }

        return $profile;
    }

    private function assertMode(MaintenanceVehicleProfile $profile, string $type): void
    {
        $supported = match ($type) {
            MaintenanceMeterReading::TYPE_ODOMETER_KM => $profile->usesOdometer(),
            MaintenanceMeterReading::TYPE_HOURMETER_HOURS => $profile->usesHourmeter(),
            default => false,
        };
        if (! $supported) {
            throw ValidationException::withMessages(['meter_type' => ['Jenis meter tidak sesuai dengan mode kendaraan.']]);
        }
    }

    private function assertChronology(MaintenanceVehicleProfile $profile, string $type, string $at, string $value): void
    {
        $query = MaintenanceMeterReading::query()->where('vehicle_profile_id', $profile->id)->where('meter_type', $type);
        // Locking reads rather than repeatable-read snapshots; strict time
        // inequalities exclude the reading currently being corrected.
        $before = (clone $query)->where('measured_at', '<', $at)->orderByDesc('measured_at')->lockForUpdate()->first();
        $after = (clone $query)->where('measured_at', '>', $at)->orderBy('measured_at')->lockForUpdate()->first();
        $milli = StockDecimal::parse($value);

        if (($before !== null && $milli < StockDecimal::parse((string) $before->reading_value))
            || ($after !== null && $milli > StockDecimal::parse((string) $after->reading_value))) {
            throw ValidationException::withMessages([
                'reading_value' => ['Nilai meter harus berada dalam urutan pembacaan sebelumnya dan sesudahnya.'],
            ]);
        }
    }

    private function normalizeValue(mixed $value, string $field): string
    {
        try {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Meter value must be a decimal string.');
            }

            return StockDecimal::format(StockDecimal::parse($value));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => ['Nilai meter harus string desimal nonnegatif, maksimal 15 digit dan 3 desimal.']]);
        }
    }

    private function measurementTime(mixed $value): string
    {
        if (is_string($value) && str_ends_with($value, 'Z')) {
            $value = substr($value, 0, -1).'+00:00';
        }
        $date = is_string($value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value)
            : false;

        if ($date === false || $date->format('Y-m-d\TH:i:sP') !== $value
            || abs($date->getOffset()) > 14 * 3600) {
            throw ValidationException::withMessages(['measured_at' => ['Waktu harus ISO 8601 dengan offset eksplisit dan presisi detik.']]);
        }

        $utc = $date->setTimezone(new DateTimeZone('UTC'));
        if ((int) $utc->format('Y') < 1000 || (int) $utc->format('Y') > 9999 || $utc > now('UTC')) {
            throw ValidationException::withMessages(['measured_at' => ['Waktu pengukuran di luar rentang valid atau berada di masa depan.']]);
        }

        return $utc->format('Y-m-d H:i:s');
    }

    private function audit(MaintenanceMeterReading $reading, User $actor, string $action, ?string $before, string $after, ?string $reason): void
    {
        $event = new MaintenanceMeterReadingEvent();
        $event->meter_reading_id = $reading->id;
        $event->changed_by = $actor->id;
        $event->action = $action;
        $event->before_value = $before;
        $event->after_value = $after;
        $event->reason = $reason;
        $event->created_at = now();
        $event->save();
    }
}
