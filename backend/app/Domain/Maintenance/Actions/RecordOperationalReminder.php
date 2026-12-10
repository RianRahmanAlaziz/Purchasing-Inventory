<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalReminder;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveDailyVehicleCompliance;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class RecordOperationalReminder
{
    public function __construct(private readonly ResolveDailyVehicleCompliance $compliance) {}

    public static function rules(): array
    {
        return [
            'obligation_date' => ['required', 'string', 'date_format:Y-m-d'],
            'recipient_user_id' => ['required', 'integer', 'min:1'],
            'channel' => ['required', 'string', 'max:50'],
            'note' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /** @return array{row:MaintenanceOperationalReminder,replayed:bool} */
    public function record(MaintenanceVehicleProfile $initial, array $data, User $actor): array
    {
        Gate::forUser($actor)->authorize('recordReminder', $initial);
        foreach (['channel', 'note'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $data = OperationalCalendarInput::validate($data, self::rules());
        $key = strtolower($data['idempotency_key']);
        $date = $data['obligation_date'];
        if ((int) substr($date, 0, 4) < 1000 || $date > CarbonImmutable::now('Asia/Jakarta')->toDateString()) {
            throw ValidationException::withMessages(['obligation_date' => ['Tanggal kewajiban tidak valid atau berada di masa depan.']]);
        }

        $fingerprint = hash('sha256', json_encode([
            (int) $actor->id, (int) $initial->id, $date, (int) $data['recipient_user_id'], $data['channel'], $data['note'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $write = function () use ($initial, $data, $actor, $date, $key, $fingerprint): array {
            // Same order as meter, enrollment, PIC and exemption mutations.
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($initial->asset_id);
            $profile = MaintenanceVehicleProfile::query()->lockForUpdate()->findOrFail($initial->id);
            if ((int) $profile->asset_id !== (int) $asset->id) {
                throw new OperationalCalendarConflict('Relasi kendaraan dan aset berubah.');
            }
            $profile->setRelation('asset', $asset);
            $freshActor = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($freshActor)->authorize('recordReminder', $profile);

            // Replay before business-state recheck: a successful past action stays replayable.
            $existing = MaintenanceOperationalReminder::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->actor_id !== (int) $actor->id
                    || (int) $existing->vehicle_profile_id !== (int) $profile->id
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new OperationalCalendarConflict('Idempotency key sudah digunakan untuk tindakan berbeda.');
                }

                return ['row' => $existing, 'replayed' => true];
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            // Locking reads bypass an earlier repeatable-read snapshot.
            $state = $this->compliance->resolve($profile, $date, $at, currentRead: true);
            if ($state['obligation_status'] !== 'overdue' || $state['calendar_version_id'] === null) {
                throw new OperationalCalendarConflict('Reminder hanya dapat dicatat untuk kewajiban overdue.');
            }
            $pic = $state['follow_up_pic'];
            if ($pic['status'] !== 'assigned' || $pic['assignment_id'] === null
                || (int) $pic['user_id'] !== (int) $data['recipient_user_id']) {
                throw new OperationalCalendarConflict('PIC aktif berubah atau belum tersedia. Muat ulang laporan.');
            }

            $row = new MaintenanceOperationalReminder();
            $row->vehicle_profile_id = $profile->id;
            $row->obligation_date = $date;
            $row->calendar_version_id = $state['calendar_version_id'];
            $row->pic_assignment_id = $pic['assignment_id'];
            $row->recipient_user_id = $pic['user_id'];
            $row->actor_id = $freshActor->id;
            $row->channel = $data['channel'];
            $row->note = $data['note'];
            $row->reminded_at = $at;
            $row->created_at = $at;
            $row->idempotency_key = $key;
            $row->fingerprint = $fingerprint;
            $row->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        };

        try {
            return DB::transaction($write, attempts: 3);
        } catch (QueryException $exception) {
            // A global key can race across different vehicle locks. Retry in a
            // new transaction to reauthorize and compare the committed winner.
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062
                || ! str_contains($exception->getMessage(), 'maint_rem_idem_uq')) {
                throw $exception;
            }

            return DB::transaction($write, attempts: 3);
        }
    }
}
