<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderGaRecipient;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Publish a complete immutable company configuration, never dispatch. */
final class PublishPreventiveReminderConfig
{
    public static function rules(): array
    {
        return [
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'enabled' => ['required', 'boolean'],
            'max_attempts' => ['required', 'integer', 'between:1,10'],
            'ga_user_ids' => ['present', 'array', 'list', 'max:100'],
            'ga_user_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    /** @return array{row:MaintenanceReminderConfigVersion,replayed:bool} */
    public function publish(int $companyId, array $data, User $actor): array
    {
        Gate::forUser($actor)->authorize('managePreventiveReminderConfig', MaintenanceVehicleProfile::class);
        $data = OperationalCalendarInput::validate($data, self::rules());
        $ids = array_map('intval', $data['ga_user_ids']);
        sort($ids, SORT_NUMERIC);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ga_user_ids' => ['Penerima GA tidak boleh duplikat.']]);
        }
        $enabled = (bool) $data['enabled'];
        if ($enabled && $ids === []) {
            throw ValidationException::withMessages(['ga_user_ids' => ['Konfigurasi aktif wajib menetapkan minimal satu GA PT.']]);
        }
        $effective = $data['effective_from'];
        if ((int) substr($effective, 0, 4) < 1000) {
            throw ValidationException::withMessages(['effective_from' => ['Tanggal efektif di luar rentang yang didukung.']]);
        }

        return DB::transaction(function () use ($companyId, $data, $actor, $ids, $enabled, $effective): array {
            // Serialize publication for one PT. Future intent/worker Actions
            // must agree on lock order and recheck the effective version.
            Company::query()->lockForUpdate()->findOrFail($companyId);
            $fresh = User::query()->sharedLock()->findOrFail($actor->id);
            Gate::forUser($fresh)->authorize('managePreventiveReminderConfig', MaintenanceVehicleProfile::class);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, $companyId);

            $existing = MaintenanceReminderConfigVersion::query()->where('company_id', $companyId)
                ->where('effective_from', $effective)->lockForUpdate()->first();
            if ($existing !== null) {
                $storedIds = $existing->gaRecipients()->orderBy('user_id')->pluck('user_id')
                    ->map(fn ($id) => (int) $id)->all();
                if ((int) $existing->published_by !== (int) $fresh->id
                    || $existing->enabled !== $enabled || $existing->max_attempts !== (int) $data['max_attempts']
                    || $existing->reason !== $data['reason'] || $storedIds !== $ids
                    || $existing->channel !== MaintenanceReminderConfigVersion::CHANNEL
                    || $existing->timezone !== MaintenanceReminderConfigVersion::TIMEZONE
                    || $existing->scan_time !== MaintenanceReminderConfigVersion::SCAN_TIME
                    || $existing->repeat_days !== MaintenanceReminderConfigVersion::REPEAT_DAYS) {
                    throw new PreventiveReminderConflict('Tanggal efektif sudah digunakan oleh konfigurasi berbeda.');
                }

                // Acknowledge historical publication only. It is not a
                // fresh attestation of recipient eligibility.
                return ['row' => $existing->load('gaRecipients'), 'replayed' => true];
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            if ($effective <= $at->setTimezone(MaintenanceReminderConfigVersion::TIMEZONE)->toDateString()) {
                throw new PreventiveReminderConflict('Tanggal efektif harus setelah hari ini (WIB).');
            }
            $last = MaintenanceReminderConfigVersion::query()->where('company_id', $companyId)
                ->orderByDesc('effective_from')->lockForUpdate()->first();
            if ($last !== null && ($effective <= $last->effective_from->toDateString()
                || $last->published_at->greaterThan($at))) {
                throw new PreventiveReminderConflict('Tanggal efektif atau histori publikasi tidak konsisten.');
            }

            $recipients = User::query()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
            foreach ($ids as $id) {
                $recipient = $recipients->get($id);
                if ($recipient === null || ! app(ResolveMaintenanceCompanyScope::class)->allows($recipient, $companyId) || ! Gate::forUser($recipient)->allows('receivePreventiveReminders', MaintenanceVehicleProfile::class)) {
                    throw ValidationException::withMessages(['ga_user_ids' => ['Penerima GA harus merupakan akun aktif dengan akses reminder dan hak baca Maintenance yang sesuai.']]);
                }
            }

            $config = new MaintenanceReminderConfigVersion;
            $config->forceFill([
                'company_id' => $companyId, 'effective_from' => $effective, 'enabled' => $enabled,
                'channel' => MaintenanceReminderConfigVersion::CHANNEL,
                'timezone' => MaintenanceReminderConfigVersion::TIMEZONE,
                'scan_time' => MaintenanceReminderConfigVersion::SCAN_TIME,
                'repeat_days' => MaintenanceReminderConfigVersion::REPEAT_DAYS,
                'max_attempts' => (int) $data['max_attempts'],
                'published_by' => $fresh->id, 'published_at' => $at, 'reason' => $data['reason'],
            ])->save();
            foreach ($ids as $id) {
                $mapping = new MaintenanceReminderGaRecipient;
                $mapping->forceFill(['config_version_id' => $config->id, 'user_id' => $id])->save();
            }

            return ['row' => $config->refresh()->load('gaRecipients'), 'replayed' => false];
        }, attempts: 3);
    }
}
