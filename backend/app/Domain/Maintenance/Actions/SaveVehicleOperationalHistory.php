<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalEnrollment;
use App\Domain\Maintenance\Models\MaintenanceVehiclePicAssignment;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SaveVehicleOperationalHistory
{
    public static function enrollmentRules(): array
    {
        return [
            'calendar_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'eligible' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public static function picRules(): array
    {
        return [
            'user_id' => ['present', 'nullable', 'integer', 'min:1'],
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    /**
     * Internal lifecycle effect only: caller owns the Asset/Profile locks
     * and surrounding authorized profile transaction. Never backfill legacy rows.
     */
    public function initializeEligibility(MaintenanceAsset $asset, MaintenanceVehicleProfile $profile, User $actor): void
    {
        if (! $this->eligible($asset, $profile)
            || $profile->operationalEnrollments()->lockForUpdate()->first(['id']) !== null) {
            return;
        }

        $calendar = MaintenanceOperationalCalendar::query()->where('company_id', $asset->company_id)->first();
        if ($calendar === null) {
            return; // Unknown until explicit prospective enrollment.
        }

        $this->appendEnrollment($profile, $calendar, CarbonImmutable::now('Asia/Jakarta')->addDay()->toDateString(),
            true, $actor, 'Inisialisasi kewajiban otomatis dari perubahan profil kendaraan yang sah.');
    }

    public function enroll(int $profileId, array $data, User $actor): MaintenanceOperationalEnrollment
    {
        $data = OperationalCalendarInput::validate($data, self::enrollmentRules());

        return DB::transaction(function () use ($profileId, $data, $actor): MaintenanceOperationalEnrollment {
            [$asset, $profile] = $this->lockProfile($profileId);
            Gate::forUser($actor->fresh())->authorize('manageEnrollment', $profile);
            OperationalCalendarInput::assertFuture($data['effective_from']);

            $calendar = MaintenanceOperationalCalendar::query()->whereKey((int) $data['calendar_id'])
                ->where('company_id', $asset->company_id)->first();
            if ($calendar === null || ! Company::query()->whereKey($asset->company_id)->exists()) {
                throw ValidationException::withMessages(['calendar_id' => ['Kalender harus milik PT pemilik kendaraan yang tersedia.']]);
            }

            $last = $profile->operationalEnrollments()->lockForUpdate()->first();
            $eligible = (bool) $data['eligible'];
            if ($eligible !== $this->eligible($asset, $profile)) {
                throw new OperationalCalendarConflict('Kewajiban harus sesuai kelayakan aktual kendaraan. Gunakan pengecualian resmi untuk kendaraan aktif.');
            }
            if ($last === null && ! $eligible) {
                throw new OperationalCalendarConflict('Tidak ada histori kewajiban yang dapat dihentikan.');
            }
            if ($last !== null && ($data['effective_from'] <= $last->effective_from->toDateString()
                    || ($last->eligible === $eligible && (int) $last->calendar_id === (int) $calendar->id))) {
                throw new OperationalCalendarConflict('Tanggal efektif atau perubahan kewajiban tidak valid.');
            }

            return $this->appendEnrollment($profile, $calendar, $data['effective_from'], $eligible, $actor, $data['reason']);
        }, attempts: 3);
    }

    public function assign(int $profileId, array $data, User $actor): MaintenanceVehiclePicAssignment
    {
        $data = OperationalCalendarInput::validate($data, self::picRules());

        return DB::transaction(function () use ($profileId, $data, $actor): MaintenanceVehiclePicAssignment {
            [$asset, $profile] = $this->lockProfile($profileId);
            Gate::forUser($actor->fresh())->authorize('managePic', $profile);
            OperationalCalendarInput::assertFuture($data['effective_from']);
            $userId = $data['user_id'] === null ? null : (int) $data['user_id'];

            if ($userId !== null) {
                if (! $this->eligible($asset, $profile)
                    || ! Company::query()->whereKey($asset->company_id)->exists()) {
                    throw new OperationalCalendarConflict('PIC hanya dapat ditugaskan pada kendaraan aktif dengan odometer.');
                }
                $pic = User::query()->lockForUpdate()->find($userId);
                if ($pic === null || ! $pic->is_active) {
                    throw ValidationException::withMessages(['user_id' => ['PIC harus merupakan akun aktif.']]);
                }
            }

            $last = $profile->picAssignments()->lockForUpdate()->first();
            if (($last === null && $userId === null)
                || ($last !== null && ($data['effective_from'] <= $last->effective_from->toDateString()
                    || ($last->user_id === null ? null : (int) $last->user_id) === $userId))) {
                throw new OperationalCalendarConflict('Tanggal efektif atau perubahan penugasan PIC tidak valid.');
            }

            $row = new MaintenanceVehiclePicAssignment();
            $row->vehicle_profile_id = $profile->id;
            $row->user_id = $userId;
            $row->effective_from = $data['effective_from'];
            $row->changed_by = $actor->id;
            $row->reason = $data['reason'];
            $row->created_at = now();
            $row->save();

            return $row->load('pic:id,name,is_active');
        }, attempts: 3);
    }

    private function eligible(MaintenanceAsset $asset, MaintenanceVehicleProfile $profile): bool
    {
        return $asset->is_active && $asset->asset_type === 'vehicle' && $profile->usesOdometer();
    }

    private function lockProfile(int $profileId): array
    {
        $assetId = MaintenanceVehicleProfile::query()->whereKey($profileId)->value('asset_id');
        abort_if($assetId === null, 404);
        $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
        $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($profileId);
        if ((int) $profile->asset_id !== (int) $asset->id) {
            throw new OperationalCalendarConflict('Relasi profil dan aset berubah.');
        }

        return [$asset, $profile];
    }

    private function appendEnrollment(MaintenanceVehicleProfile $profile, MaintenanceOperationalCalendar $calendar, string $date,
        bool $eligible, User $actor, string $reason): MaintenanceOperationalEnrollment
    {
        $row = new MaintenanceOperationalEnrollment();
        $row->vehicle_profile_id = $profile->id;
        $row->calendar_id = $calendar->id;
        $row->effective_from = $date;
        $row->eligible = $eligible;
        $row->changed_by = $actor->id;
        $row->reason = $reason;
        $row->created_at = now();
        $row->save();

        return $row;
    }
}
