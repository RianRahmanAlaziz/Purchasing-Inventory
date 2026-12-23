<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class AuthorizeMaintenanceWorkOrderPart
{
    public function execute(int $woId, int $itemId, string $quantity, int $expectedSequence, string $reason, string $key, User $actor): array
    {
        Gate::forUser($actor)->authorize('planPart', MaintenanceWorkOrder::class);
        $qty = StockDecimal::parse($quantity);
        $reason = trim($reason);
        $key = strtolower($key);
        if ($qty <= 0 || $expectedSequence < 0 || $expectedSequence > 4294967295
            || $reason === '' || mb_strlen($reason) > 2000 || ! Str::isUuid($key)) {
            throw new StockConflictException('Kebutuhan spare part tidak valid.');
        }
        $actorId = (int) $actor->id;
        $hash = hash('sha256', json_encode(['maintenance-part:plan:v1', $woId, $itemId, $qty, $expectedSequence, $reason, $actorId], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly) use ($woId, $itemId, $qty, $expectedSequence, $reason, $key, $actorId, $hash): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $hint = MaintenanceWorkOrder::query()->find($woId);
            $asset = $hint === null ? null : MaintenanceAsset::query()->sharedLock()->find($hint->asset_id);
            $company = $asset === null ? null : Company::query()->sharedLock()->find($asset->company_id);
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize('planPart', MaintenanceWorkOrder::class);
            abort_if($hint === null, 404);
            if ($hint->request_id === null) {
                throw new StockConflictException('Work Order belum mendukung kebutuhan spare part.');
            }
            $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $requestState = app(ResolveMaintenanceRequestState::class)->resolve($parent, $at, lockForUpdate: true);
            $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($woId);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $wo->company_id);
            $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at, lockForUpdate: true);
            if ($parent->source_system !== 'local' || $parent->requester_id === null
                || (int) $parent->requester_id !== (int) $parent->recorded_by
                || (int) $wo->request_id !== (int) $parent->id || $wo->work_type !== 'corrective'
                || $requestState['status'] === 'unknown' || $state['status'] === 'unknown'
                || (int) $wo->asset_id !== $requestState['reviewed_asset_id']
                || (int) $wo->company_id !== $requestState['reviewed_company_id']) {
                throw new StockConflictException('Histori Work Order tidak konsisten.');
            }
            // Parent lock serializes planning against issue and cancellation.
            $existing = $wo->parts()->where('item_id', $itemId)->lockForUpdate()->first();
            $item = Item::query()->lockForUpdate()->find($itemId);
            $prior = MaintenanceWorkOrderPart::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if ((int) $prior->work_order_id !== $woId || (int) $prior->item_id !== $itemId
                    || (int) $prior->authorized_by !== $actorId || StockDecimal::parse((string) $prior->qty_requested) !== $qty
                    || $prior->reason !== $reason || ! hash_equals($prior->fingerprint, $hash)) {
                    throw new StockConflictException('Identitas kebutuhan spare part sudah digunakan.');
                }

                return ['part' => $prior, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($existing !== null) {
                throw new StockConflictException('Kebutuhan SKU ini sudah dicatat pada Work Order.');
            }
            if ($requestState['status'] !== 'converted_to_work_order'
                || ! in_array($state['status'], ['draft', 'assigned', 'in_progress'], true)
                || $state['sequence_no'] !== $expectedSequence
                || $asset === null || ! $asset->is_active || $company === null
                || (int) $asset->id !== (int) $wo->asset_id || (int) $asset->company_id !== (int) $wo->company_id) {
                throw new StockConflictException('Status, urutan, aset atau PT Work Order tidak valid.');
            }
            // Planning may precede stock arrival; it does not reserve stock.
            if ($item === null || ! $item->is_active || $item->item_type !== 'consumable'
                || trim((string) $item->unit) === '' || mb_strlen((string) $item->unit) > 100) {
                throw new StockConflictException('SKU spare part tidak memenuhi syarat.');
            }
            $part = new MaintenanceWorkOrderPart;
            $part->forceFill(['work_order_id' => $woId, 'item_id' => $itemId,
                'qty_requested' => StockDecimal::format($qty), 'unit_snapshot' => $item->unit,
                'authorized_by' => $actorId, 'reason' => $reason, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $hash])->save();

            return ['part' => $part->refresh(), 'replayed' => false];
        };
        try {
            return DB::transaction(fn () => $write(false), attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            $result = DB::transaction(fn () => $write(true), attempts: 3);
            if ($result !== null) {
                return $result;
            }
            throw new StockConflictException('Kebutuhan atau identitas spare part sudah digunakan.');
        }
    }
}
