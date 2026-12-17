<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Policies\MaintenanceVehicleLoanPolicy;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class CreateMaintenanceVehicleLoan
{
    public function execute(int $assetId, string $start, string $end, string $purpose, string $key, User $actor): array
    {
        $startAt = $this->date($start);
        $endAt = $this->date($end);
        $purpose = trim($purpose);
        $key = strtolower(trim($key));
        if ($endAt <= $startAt || $purpose === '' || mb_strlen($purpose) > 2000 || ! Str::isUuid($key)) {
            throw ValidationException::withMessages(['loan' => 'Periode, tujuan atau key tidak valid.']);
        }
        $hash = hash('sha256', json_encode(['vehicle-loan:v1', (int) $actor->id, $assetId,
            $startAt->toISOString(), $endAt->toISOString(), $purpose], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly = false) use ($assetId, $startAt, $endAt, $purpose, $key, $actor, $hash): array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire();
            }
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($assetId);
            $company = Company::query()->whereKey($asset->company_id)->sharedLock()->first();
            $user = User::query()->lockForUpdate()->find($actor->id);
            abort_unless($user && $company && app(MaintenanceVehicleLoanPolicy::class)->create($user, (int) $company->id), 403);
            $prior = MaintenanceVehicleLoan::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $hash) && (int) $prior->company_id === (int) $company->id, 409);
                return ['loan' => $prior, 'replayed' => true];
            }
            abort_if($replayOnly, 409);
            $profile = $asset->vehicleProfile()->lockForUpdate()->first();
            abort_unless($asset->is_active && $asset->asset_type === 'vehicle' && $profile && $profile->usesOdometer(), 409, 'Kendaraan tidak memenuhi syarat.');
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            if ($startAt <= $now) {
                throw ValidationException::withMessages(['planned_start_at' => 'Waktu mulai harus di masa depan.']);
            }
            $loan = new MaintenanceVehicleLoan();
            $loan->forceFill(['loan_no' => 'VL-'.Str::ulid(), 'asset_id' => $assetId,
                'company_id' => $company->id, 'borrower_id' => $user->id, 'planned_start_at' => $startAt,
                'planned_end_at' => $endAt, 'purpose' => $purpose, 'status' => 'requested',
                'created_at' => $now, 'idempotency_key' => $key, 'fingerprint' => $hash])->save();
            return ['loan' => $loan->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction(fn () => $write(), 3);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(fn () => $write(true), 3);
        }
    }

    private function date(string $value): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw ValidationException::withMessages(['period' => 'Gunakan ISO 8601 dengan offset dan detik.']);
        }
        $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
            if ($date && $date->format('Y-m-d\TH:i:sP') === $normalized && $date->utc()->year >= 1970 && $date->utc()->year <= 9998) {
                return $date->utc();
            }
        } catch (\Exception) {
            // Invalid calendar date.
        }
        throw ValidationException::withMessages(['period' => 'Tanggal tidak valid.']);
    }
}
