<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemptionEvent;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SaveVehicleExemption
{
    public static function requestRules(): array
    {
        return [
            'vehicle_profile_id' => ['required', 'integer', 'min:1'],
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public static function decisionRules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }

    public function request(array $data, User $actor): MaintenanceVehicleExemption
    {
        Gate::forUser($actor)->authorize('create', MaintenanceVehicleExemption::class);
        $data = OperationalCalendarInput::validate($data, self::requestRules());
        foreach (['from_date', 'to_date'] as $key) {
            if ((int) substr($data[$key], 0, 4) < 1000) {
                throw ValidationException::withMessages([$key => ['Tanggal di luar rentang yang didukung.']]);
            }
        }

        return DB::transaction(function () use ($data, $actor): MaintenanceVehicleExemption {
            [$asset, $profile] = $this->lockProfile((int) $data['vehicle_profile_id']);
            Gate::forUser($actor->fresh())->authorize('create', MaintenanceVehicleExemption::class);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($actor, (int) $profile->asset->company_id);
            $from = $data['from_date'];
            $to = $data['to_date'];
            $this->assertEligible($asset, $profile, $from, $to);
            $this->assertNoApprovedOverlap($profile, $from, $to);
            $at = CarbonImmutable::now('UTC');
            $this->assertCutoff($from, $at);

            $row = new MaintenanceVehicleExemption;
            $row->vehicle_profile_id = $profile->id;
            $row->from_date = $from;
            $row->to_date = $to;
            $row->status = MaintenanceVehicleExemption::STATUS_REQUESTED;
            $row->reason = $data['reason'];
            $row->requested_by = $actor->id;
            $row->requested_at = $at;
            $row->save();
            $this->audit($row, $actor, null, $data['reason']);

            return $row->refresh()->load('events');
        }, attempts: 3);
    }

    public function decide(int $exemptionId, bool $approve, array $data, User $actor): MaintenanceVehicleExemption
    {
        $initial = MaintenanceVehicleExemption::query()->findOrFail($exemptionId);
        Gate::forUser($actor)->authorize('decide', $initial);
        $data = OperationalCalendarInput::validate($data, self::decisionRules());

        return DB::transaction(function () use ($initial, $exemptionId, $approve, $data, $actor): MaintenanceVehicleExemption {
            [$asset, $profile] = $this->lockProfile((int) $initial->vehicle_profile_id);
            $row = MaintenanceVehicleExemption::query()->where('vehicle_profile_id', $profile->id)
                ->lockForUpdate()->findOrFail($exemptionId);
            Gate::forUser($actor->fresh())->authorize('decide', $row);
            abort_if((int) $row->requested_by === (int) $actor->id, 403);
            if ($row->status !== MaintenanceVehicleExemption::STATUS_REQUESTED) {
                throw new OperationalCalendarConflict('Pengajuan sudah memiliki keputusan final.');
            }
            $from = $row->from_date->toDateString();
            $to = $row->to_date->toDateString();
            if ($approve) {
                $this->assertEligible($asset, $profile, $from, $to);
                $this->assertNoApprovedOverlap($profile, $from, $to);
            }
            $at = CarbonImmutable::now('UTC');
            if ($approve) {
                $this->assertCutoff($from, $at);
            }

            $before = $this->snapshot($row);
            $row->status = $approve ? MaintenanceVehicleExemption::STATUS_APPROVED : MaintenanceVehicleExemption::STATUS_REJECTED;
            $row->decided_by = $actor->id;
            $row->decided_at = $at;
            $row->decision_reason = $data['reason'];
            $row->save();
            $this->audit($row, $actor, $before, $data['reason']);

            return $row->refresh()->load('events');
        }, attempts: 3);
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

    private function assertEligible(MaintenanceAsset $asset, MaintenanceVehicleProfile $profile, string $from, string $to): void
    {
        if (! $asset->is_active || $asset->asset_type !== 'vehicle' || ! $profile->usesOdometer()
            || ! Company::query()->whereKey($asset->company_id)->exists()) {
            throw new OperationalCalendarConflict('Pengecualian hanya untuk kendaraan aktif dengan odometer.');
        }

        $start = $profile->operationalEnrollments()->where('effective_from', '<=', $from)->lockForUpdate()->first();
        if ($start === null || ! $start->eligible) {
            throw new OperationalCalendarConflict('Periode pengecualian harus mempunyai histori kewajiban yang valid.');
        }
        $calendarId = MaintenanceOperationalCalendar::query()->where('company_id', $asset->company_id)->value('id');
        if ($calendarId === null || (int) $start->calendar_id !== (int) $calendarId) {
            throw new OperationalCalendarConflict('Kalender kewajiban tidak sesuai PT pemilik.');
        }
        if ($profile->operationalEnrollments()->where('effective_from', '>', $from)
            ->where('effective_from', '<=', $to)
            ->where(function ($query) use ($calendarId): void {
                $query->where('eligible', false)->orWhere('calendar_id', '!=', $calendarId);
            })->lockForUpdate()->first(['id']) !== null) {
            throw new OperationalCalendarConflict('Periode melintasi perubahan kewajiban yang tidak kompatibel.');
        }
    }

    private function assertNoApprovedOverlap(MaintenanceVehicleProfile $profile, string $from, string $to): void
    {
        if ($profile->exemptions()->where('status', MaintenanceVehicleExemption::STATUS_APPROVED)
            ->where('from_date', '<=', $to)->where('to_date', '>=', $from)
            ->lockForUpdate()->first(['id']) !== null) {
            throw new OperationalCalendarConflict('Periode tumpang tindih dengan pengecualian yang sudah disetujui.');
        }
    }

    private function assertCutoff(string $from, CarbonImmutable $at): void
    {
        $cutoff = CarbonImmutable::parse($from.' 16:00:00', 'Asia/Jakarta');
        if ($at->greaterThan($cutoff)) {
            throw new OperationalCalendarConflict('Batas pengajuan atau persetujuan pada tanggal mulai sudah terlewati.');
        }
    }

    private function snapshot(MaintenanceVehicleExemption $row): array
    {
        return [
            'vehicle_profile_id' => $row->vehicle_profile_id,
            'from_date' => $row->from_date->toDateString(),
            'to_date' => $row->to_date->toDateString(),
            'status' => $row->status,
            'reason' => $row->reason,
            'requested_by' => $row->requested_by,
            'requested_at' => $row->requested_at->toIso8601String(),
            'decided_by' => $row->decided_by,
            'decided_at' => $row->decided_at?->toIso8601String(),
            'decision_reason' => $row->decision_reason,
        ];
    }

    private function audit(MaintenanceVehicleExemption $row, User $actor, ?array $before, string $reason): void
    {
        $event = new MaintenanceVehicleExemptionEvent;
        $event->exemption_id = $row->id;
        $event->actor_id = $actor->id;
        $event->action = $row->status;
        $event->before_payload = $before;
        $event->after_payload = $this->snapshot($row);
        $event->reason = $reason;
        $event->created_at = now();
        $event->save();
    }
}
