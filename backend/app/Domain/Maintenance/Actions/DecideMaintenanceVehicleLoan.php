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

final class DecideMaintenanceVehicleLoan
{
    public function execute(int $id, string $command, int $sequence, string $reason, string $key, User $actor): array
    {
        $reason = trim($reason);
        $key = strtolower(trim($key));
        if (! in_array($command, ['approve', 'reject', 'cancel'], true) || ! in_array($sequence, [0, 1], true)
            || $reason === '' || mb_strlen($reason) > 2000 || ! Str::isUuid($key)) {
            throw ValidationException::withMessages(['decision' => 'Input keputusan tidak valid.']);
        }
        $hash = hash('sha256', json_encode(['vehicle-loan-decision:v1', $id, $command, $sequence, $reason, (int) $actor->id], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly = false) use ($id, $command, $sequence, $reason, $key, $actor, $hash): array {
            if (config('asset_integration.conflict_guard_enabled', false)) { app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire(); }
            $hint = MaintenanceVehicleLoan::query()->findOrFail($id);
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($hint->asset_id);
            $company = Company::withTrashed()->whereKey($hint->company_id)->sharedLock()->firstOrFail();
            $users = User::query()->whereIn('id', [$actor->id, $hint->borrower_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $user = $users->get($actor->id);
            abort_unless($user && $user->is_active, 403);
            $loan = MaintenanceVehicleLoan::query()->lockForUpdate()->findOrFail($id);
            $policy = app(MaintenanceVehicleLoanPolicy::class);
            $own = $command === 'cancel' && $sequence === 0;
            $allowed = $own ? $policy->cancelOwn($user, $loan) : $policy->{$command}($user, $loan);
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
            abort_unless($from === 'requested' || ($command === 'cancel' && $from === 'approved'), 409);
            if ($command === 'approve') {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                try { app(\App\Domain\Asset\Services\AssetConflictGuard::class)->assertLoanInventoryAllowed((int) $asset->id); }
                catch (\App\Domain\Inventory\Exceptions\StockConflictException $e) { abort(409, $e->getMessage()); }
            }
                $borrower = $users->get($loan->borrower_id);
                $profile = $asset->vehicleProfile()->lockForUpdate()->first();
                abort_unless(! $company->trashed() && $asset->is_active && $asset->asset_type === 'vehicle'
                    && (int) $asset->company_id === (int) $loan->company_id && $profile && $profile->usesOdometer()
                    && $borrower && $policy->create($borrower, (int) $company->id)
                    && $now->lessThan($loan->planned_end_at), 409, 'Kendaraan atau peminjam tidak memenuhi syarat.');
                // Asset row serializes competing approvals, including empty booking sets.
                $others = MaintenanceVehicleLoan::query()->where('asset_id', $asset->id)->where('id', '!=', $id)
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($others as $other) {
                    $otherState = $resolver->resolve($other, $now, true);
                    abort_if($otherState['status'] === 'unknown', 409, 'Histori kendaraan tidak konsisten.');
                    if (in_array($otherState['status'], ['approved', 'handed_over'], true)
                        && $other->planned_start_at->lessThan($loan->planned_end_at)
                        && $other->planned_end_at->greaterThan($loan->planned_start_at)) {
                        abort(409, 'Jadwal kendaraan bentrok.');
                    }
                }
            }
            $to = match ($command) { 'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled' };
            $event = new MaintenanceVehicleLoanEvent();
            $event->forceFill(['vehicle_loan_id' => $id, 'sequence_no' => $sequence + 1,
                'event_type' => $command, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $user->id, 'reason' => $reason, 'created_at' => $now,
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
