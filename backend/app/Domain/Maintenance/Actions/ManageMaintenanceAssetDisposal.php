<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposalEvent;
use App\Domain\Maintenance\Queries\ResolveMaintenanceAssetDisposalState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManageMaintenanceAssetDisposal
{
    public function create(array $data, User $actor): array
    {
        $data = OperationalCalendarInput::validate($data, [
            'asset_id' => ['required', 'integer', 'min:1'],
            'disposal_type' => ['required', 'string', 'in:sale,scrap'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        if (! is_int($data['asset_id'])) {
            throw ValidationException::withMessages(['asset_id' => 'Gunakan integer JSON.']);
        }
        $key = strtolower($data['idempotency_key']);
        $hash = hash('sha256', json_encode(['asset-disposal:create:v1', (int) $actor->id,
            $data['asset_id'], $data['disposal_type'], $data['reason']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($data, $actor, $key, $hash): array {
            $this->coordinate();
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($data['asset_id']);
            $office = $this->linkedOffice($asset);
            $owner = (int) $asset->company_id;
            $location = (int) ($office?->company_id ?? $owner);
            $this->authorize($actor, 'create', $owner, $location);
            $prior = MaintenanceAssetDisposal::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                abort_unless(hash_equals($prior->fingerprint, $hash), 409, 'Idempotency conflict.');
                $this->authorize($actor, 'create', (int) $prior->company_id, (int) $prior->location_company_id);
                $this->state($prior);

                return ['row' => $prior, 'replayed' => true];
            }
            abort_unless($asset->is_active, 409, 'Aset tidak aktif.');
            $this->assertNoOtherReservation((int) $asset->id);
            $row = new MaintenanceAssetDisposal();
            $row->forceFill([
                'disposal_no' => 'DSP-'.Str::ulid(),
                'asset_id' => $asset->id, 'company_id' => $owner,
                'office_asset_id' => $office?->id, 'location_company_id' => $location,
                'requested_by' => $actor->id, 'disposal_type' => $data['disposal_type'],
                'reason' => $data['reason'], 'status' => 'requested',
                'created_at' => CarbonImmutable::now('UTC')->startOfSecond(),
                'idempotency_key' => $key, 'fingerprint' => $hash,
            ])->save();

            return ['row' => $row->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    public function transition(int $id, string $operation, array $data, User $actor): array
    {
        abort_unless(in_array($operation, ['approve', 'reject', 'cancel', 'complete'], true), 404);
        abort_unless($actor->can('maintenance.asset-disposals.view') && $actor->can('maintenance.asset-disposals.'.$operation), 403);
        if (isset($data['release_reference']) && is_string($data['release_reference'])) {
            $data['release_reference'] = trim($data['release_reference']);
        }
        $data = OperationalCalendarInput::validate($data, [
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            ...($operation === 'complete' ? ['release_reference' => ['required', 'string', 'max:500']] : []),
        ]);
        if (! is_int($data['expected_sequence_no'])) {
            throw ValidationException::withMessages(['expected_sequence_no' => 'Gunakan integer JSON.']);
        }
        $key = strtolower($data['idempotency_key']);
        $reference = $data['release_reference'] ?? null;
        $hash = hash('sha256', json_encode(['asset-disposal:event:v1', $id, $operation, (int) $actor->id,
            $data['expected_sequence_no'], $data['reason'], $reference], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($id, $operation, $data, $actor, $key, $reference, $hash): array {
            $this->coordinate();
            $row = MaintenanceAssetDisposal::query()->lockForUpdate()->findOrFail($id);
            $asset = MaintenanceAsset::query()->lockForUpdate()->findOrFail($row->asset_id);
            $this->authorize($actor, $operation, (int) $row->company_id, (int) $row->location_company_id);
            if (in_array($operation, ['approve', 'reject'], true)) {
                abort_if((int) $row->requested_by === (int) $actor->id, 403, 'Keputusan harus oleh petugas lain.');
            }
            $state = $this->state($row);
            $prior = MaintenanceAssetDisposalEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                abort_unless((int) $prior->disposal_id === $id && hash_equals($prior->fingerprint, $hash), 409, 'Idempotency conflict.');

                return ['row' => $row->refresh(), 'event' => $prior, 'replayed' => true];
            }
            abort_unless($state['sequence_no'] === $data['expected_sequence_no'], 409, 'Sequence tidak sesuai.');
            $from = $state['status'];
            $to = match ([$from, $operation]) {
                ['requested', 'approve'] => 'approved',
                ['requested', 'reject'] => 'rejected',
                ['requested', 'cancel'], ['approved', 'cancel'] => 'cancelled',
                ['approved', 'complete'] => 'completed',
                default => null,
            };
            abort_if($to === null, 409, 'Perubahan status disposal tidak diizinkan.');

            if (in_array($operation, ['approve', 'complete'], true)) {
                $office = $this->eligible($row, $asset);
                if ($operation === 'complete') {
                    $this->release($row, $asset, $office, $actor, $data['reason']);
                }
            }

            $event = new MaintenanceAssetDisposalEvent();
            $event->forceFill([
                'disposal_id' => $row->id, 'sequence_no' => $state['sequence_no'] + 1,
                'event_type' => $operation, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $actor->id, 'reason' => $data['reason'], 'release_reference' => $reference,
                'created_at' => CarbonImmutable::now('UTC')->startOfSecond(),
                'idempotency_key' => $key, 'fingerprint' => $hash,
            ])->save();
            $row->forceFill(['status' => $to])->save();
            $this->state($row->refresh());

            return ['row' => $row, 'event' => $event->refresh(), 'replayed' => false];
        }, attempts: 3);
    }

    public function authorize(User $actor, string $operation, int $owner, int $location, bool $lock = true): void
    {
        $companyIds = array_values(array_unique([$owner, $location]));
        sort($companyIds, SORT_NUMERIC);
        foreach ($companyIds as $companyId) {
            $companies = Company::query();
            if ($lock) {
                $companies->sharedLock();
            }
            abort_unless($companies->whereKey($companyId)->first() !== null, 403);
        }
        $query = User::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $user = $query->find($actor->id);
        abort_unless($user && $user->is_active && $user->roles()->where('guard_name', 'web')->exists()
            && $user->can('maintenance.asset-disposals.view')
            && $user->can('maintenance.asset-disposals.'.$operation), 403);
        $scope = app(ResolveMaintenanceCompanyScope::class);
        foreach ($companyIds as $companyId) {
            abort_unless($scope->history((int) $user->id, $companyId, $lock)['granted'], 403);
        }
    }

    public function state(MaintenanceAssetDisposal $row, bool $lock = true): array
    {
        $state = app(ResolveMaintenanceAssetDisposalState::class)->resolve($row, $lock);
        abort_if($state['status'] === 'unknown', 409, 'Histori disposal tidak konsisten.');

        return $state;
    }

    private function coordinate(): void
    {
        abort_unless(config('asset_integration.conflict_guard_enabled', false), 409, 'Integrasi disposal belum diaktifkan.');
        app(AssetTransactionCoordinator::class)->acquire();
    }

    private function linkedOffice(MaintenanceAsset $asset): ?OfficeAsset
    {
        if ($asset->office_asset_id === null) {
            return null;
        }
        $office = OfficeAsset::query()->lockForUpdate()->find($asset->office_asset_id);
        abort_unless($office !== null && (int) $office->item_id === (int) $asset->item_id
            && $office->asset_code === $asset->asset_code, 409, 'Identitas aset Inventory tidak konsisten.');

        return $office;
    }

    private function assertNoOtherReservation(int $assetId, ?int $excluding = null): void
    {
        $query = MaintenanceAssetDisposal::query()->where('asset_id', $assetId);
        if ($excluding !== null) {
            $query->where('id', '<>', $excluding);
        }
        foreach ($query->lockForUpdate()->get() as $other) {
            $status = $this->state($other)['status'];
            abort_if(in_array($status, ['approved', 'completed'], true), 409, 'Aset sudah memiliki disposal aktif atau selesai.');
        }
    }

    private function eligible(MaintenanceAssetDisposal $row, MaintenanceAsset $asset): ?OfficeAsset
    {
        abort_unless($asset->is_active && (int) $asset->company_id === (int) $row->company_id
            && $asset->office_asset_id == $row->office_asset_id, 409, 'Identitas atau pemilik aset berubah.');
        $this->assertNoOtherReservation((int) $asset->id, (int) $row->id);
        try {
            app(AssetConflictGuard::class)->assertNoOpenActivity((int) $asset->id);
        } catch (\App\Domain\Inventory\Exceptions\StockConflictException $e) {
            abort(409, $e->getMessage());
        }
        $office = $this->linkedOffice($asset);
        if ($office !== null) {
            abort_unless((int) $office->company_id === (int) $row->location_company_id
                && $office->holder_name === null
                && (($office->status === 'available' && in_array($office->condition, ['good', 'fair'], true))
                    || ($office->status === 'damaged' && $office->condition === 'damaged')), 409, 'Aset belum siap untuk disposal.');
        }

        return $office;
    }

    private function release(MaintenanceAssetDisposal $row, MaintenanceAsset $asset, ?OfficeAsset $office, User $actor, string $reason): void
    {
        if ($office !== null) {
            $item = Item::query()->lockForUpdate()->findOrFail($office->item_id);
            abort_unless($item->item_type === 'office_asset', 409, 'Klasifikasi aset berubah.');
            $from = $office->status;
            $key = 'asset-disposal:'.$row->id;
            if ($from === 'available') {
                try {
                    app(InventoryLedger::class)->change($item, (int) $office->company_id, -1000, (int) $actor->id,
                        'asset_disposal', ['asset_id' => $office->id, 'operation_key' => $key], 'Disposal '.$row->disposal_no);
                } catch (\App\Domain\Inventory\Exceptions\StockConflictException $e) {
                    abort(409, $e->getMessage());
                }
            }
            $office->update(['status' => 'disposed', 'holder_name' => null]);
            $office->events()->create([
                'actor_id' => $actor->id, 'action' => 'disposed', 'from_status' => $from, 'to_status' => 'disposed',
                'from_company_id' => $office->company_id, 'to_company_id' => $office->company_id,
                'from_holder' => null, 'to_holder' => null, 'operation_key' => $key,
                'reference' => ['disposal_id' => $row->id, 'reason' => $reason], 'created_at' => now(),
            ]);
        }

        $asset->forceFill(['is_active' => false])->save();
        DB::table('maintenance_asset_change_events')->insert([
            'asset_id' => $asset->id, 'changed_by' => $actor->id,
            'before_data' => json_encode(['is_active' => true], JSON_THROW_ON_ERROR),
            'after_data' => json_encode(['is_active' => false, 'disposal_id' => $row->id], JSON_THROW_ON_ERROR),
            'reason' => 'Disposal '.$row->disposal_no.': '.$reason, 'created_at' => now(),
        ]);
    }
}
