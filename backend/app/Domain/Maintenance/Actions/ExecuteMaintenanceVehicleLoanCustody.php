<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoanEvent;
use App\Domain\Maintenance\Policies\MaintenanceVehicleLoanPolicy;
use App\Domain\Maintenance\Queries\ResolveMaintenanceVehicleLoanState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class ExecuteMaintenanceVehicleLoanCustody
{
    public function execute(int $id, string $command, int $sequence, string $reason, string $key, User $actor, string $km, string $condition): array
    {
        $reason = trim($reason);
        $condition = trim($condition);
        try {
            $km = \App\Domain\Inventory\Support\StockDecimal::format(\App\Domain\Inventory\Support\StockDecimal::parse($km));
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['odometer_km' => 'KM tidak valid.']);
        }
        if ($condition === '' || mb_strlen($condition) > 2000) {
            throw ValidationException::withMessages(['condition_note' => 'Kondisi wajib diisi.']);
        }
        $key = strtolower(trim($key));
        if (! in_array($command, ['handover', 'return'], true) || ! in_array($sequence, [1, 2], true)
            || $reason === '' || mb_strlen($reason) > 2000 || ! Str::isUuid($key)) {
            throw ValidationException::withMessages(['decision' => 'Input keputusan tidak valid.']);
        }
        $hash = hash('sha256', json_encode(['vehicle-loan-custody:v1', $id, $command, $sequence, $reason, (int) $actor->id, $km, $condition], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly = false) use ($id, $command, $sequence, $reason, $key, $actor, $hash, $km, $condition): array {
            if (config('asset_integration.conflict_guard_enabled', false)) { app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire(); }
            $hint = MaintenanceVehicleLoan::query()->findOrFail($id);
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($hint->asset_id);
            $company = Company::withTrashed()->whereKey($hint->company_id)->sharedLock()->firstOrFail();
            $users = User::query()->whereIn('id', [$actor->id, $hint->borrower_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $user = $users->get($actor->id);
            abort_unless($user && $user->is_active, 403);
            $loan = MaintenanceVehicleLoan::query()->lockForUpdate()->findOrFail($id);
            $policy = app(MaintenanceVehicleLoanPolicy::class);
            $allowed = $command === 'handover' ? $policy->handover($user, $loan) : $policy->receiveReturn($user, $loan);
            abort_unless($allowed, 403);
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $resolver = app(ResolveMaintenanceVehicleLoanState::class);
            $state = $resolver->resolve($loan, $now, true);
            abort_if($state['status'] === 'unknown', 409, 'Histori tidak konsisten.');
            $prior = MaintenanceVehicleLoanEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $hash), 409, 'Idempotency conflict.');
                return ['event' => $prior, 'replayed' => true];
            }
            abort_if($replayOnly || $state['sequence_no'] !== $sequence, 409, 'Sequence tidak sesuai.');
            $from = $state['status'];
            abort_unless($from === ($command === 'handover' ? 'approved' : 'handed_over'), 409);
            $profile = $asset->vehicleProfile()->lockForUpdate()->first();
            abort_unless($profile && $profile->usesOdometer(), 409);
            $decimal = \App\Domain\Inventory\Support\StockDecimal::parse($km);
            $meters = $profile->meterReadings()->where('meter_type', 'odometer_km');
            $before = (clone $meters)->where('measured_at', '<=', $now)->orderByDesc('measured_at')->lockForUpdate()->first();
            $after = (clone $meters)->where('measured_at', '>', $now)->orderBy('measured_at')->lockForUpdate()->first();
            abort_if(($before && $decimal < \App\Domain\Inventory\Support\StockDecimal::parse($before->reading_value))
                || ($after && $decimal > \App\Domain\Inventory\Support\StockDecimal::parse($after->reading_value)), 409, 'KM bertentangan dengan histori meter.');
            if ($command === 'handover') {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                try { app(\App\Domain\Asset\Services\AssetConflictGuard::class)->assertLoanInventoryAllowed((int) $asset->id); }
                catch (\App\Domain\Inventory\Exceptions\StockConflictException $e) { abort(409, $e->getMessage()); }
            }
                $borrower = $users->get($loan->borrower_id);
                abort_unless(! $company->trashed() && $asset->is_active && $asset->asset_type === 'vehicle'
                    && (int) $asset->company_id === (int) $loan->company_id
                    && $borrower && $policy->create($borrower, (int) $company->id)
                    && $now->greaterThanOrEqualTo($loan->planned_start_at) && $now->lessThan($loan->planned_end_at), 409);
                $others = MaintenanceVehicleLoan::query()->where('asset_id', $asset->id)->where('id', '!=', $id)->orderBy('id')->lockForUpdate()->get();
                foreach ($others as $other) {
                    $otherState = $resolver->resolve($other, $now, true);
                    abort_if(in_array($otherState['status'], ['unknown', 'handed_over'], true), 409, 'Kendaraan belum kembali atau histori tidak valid.');
                    abort_if($otherState['status'] === 'approved' && $other->planned_start_at < $loan->planned_end_at
                        && $other->planned_end_at > $loan->planned_start_at, 409, 'Jadwal bentrok.');
                    if ($otherState['status'] === 'returned') {
                        abort_if($decimal < \App\Domain\Inventory\Support\StockDecimal::parse($otherState['odometer_in_km']), 409, 'KM lebih rendah dari pengembalian sebelumnya.');
                    }
                }
            } else {
                abort_if($decimal < \App\Domain\Inventory\Support\StockDecimal::parse($state['odometer_out_km']), 409, 'KM masuk lebih rendah dari KM keluar.');
            }
            $to = $command === 'handover' ? 'handed_over' : 'returned';
            $event = new MaintenanceVehicleLoanEvent();
            $event->forceFill(['vehicle_loan_id' => $id, 'sequence_no' => $sequence + 1,
                'event_type' => $command, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $user->id, 'reason' => $reason, 'odometer_km' => $km, 'condition_note' => $condition, 'created_at' => $now,
                'idempotency_key' => $key, 'fingerprint' => $hash])->save();
            abort_unless(DB::table('maintenance_vehicle_loans')->where('id', $id)->where('status', $from)
                ->update(['status' => $to]) === 1, 409);
            abort_unless($resolver->resolve($loan, $now, true)['status'] === $to, 409);
            return ['event' => $event->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction(fn () => $write(), 3);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(fn () => $write(true), 3);
        }
    }
}
