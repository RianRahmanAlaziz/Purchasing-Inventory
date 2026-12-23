<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Purchasing\Models\Order;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrderItem;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Domain\Receiving\Models\GoodsReceiptItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class RegisterAssetsFromConfirmedGrn
{
    /**
     * @param  array<string,mixed>  $payload
     * @return array{replayed: bool, data: array<string,mixed>}
     */
    public function execute(array $payload, User $actor): array
    {
        $this->authorize($actor);

        $sourceId = (int) $payload['goods_receipt_item_id'];
        $key = strtolower((string) $payload['idempotency_key']);

        foreach ($payload['units'] as $unit) {
            if (! isset($unit['office_asset_id']) || filter_var($unit['office_asset_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new AssetRegistrationConflict('Pilih ID unit aset Inventory yang valid.');
            }
        }

        $units = array_map(
            static fn (array $unit): array => [
                'office_asset_id' => (int) $unit['office_asset_id'],
                'asset_name' => $unit['asset_name'],
                'asset_type' => $unit['asset_type'],
                'serial_number' => $unit['serial_number'] ?? null,
            ],
            $payload['units']
        );

        $selectedIds = array_column($units, 'office_asset_id');
        if ($selectedIds === [] || count($selectedIds) !== count(array_unique($selectedIds))) {
            throw new AssetRegistrationConflict('Pilih unit Inventory yang berbeda untuk setiap profil.');
        }

        $fingerprint = hash('sha256', json_encode([
            'actor_id' => (int) $actor->id,
            'goods_receipt_item_id' => $sourceId,
            'units' => $units,
        ], JSON_THROW_ON_ERROR));

        // Pembacaan awal hanya menentukan ID untuk urutan lock.
        // Seluruh relasi harus diverifikasi lagi dalam transaksi.
        $source = DB::table('goods_receipt_items as gri')
            ->join(
                'goods_receipts as gr',
                'gr.id',
                '=',
                'gri.goods_receipt_id'
            )
            ->where('gri.id', $sourceId)
            ->first([
                'gri.goods_receipt_id',
                'gri.purchase_order_item_id',
                'gr.purchase_order_id',
            ]);

        if ($source === null) {
            abort(404);
        }

        try {
            return DB::transaction(function () use (
                $source,
                $sourceId,
                $key,
                $units,
                $selectedIds,
                $fingerprint,
                $actor
            ): array {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                    app(AssetTransactionCoordinator::class)->acquire();
                }

                // Konsisten dengan ConfirmGoodsReceipt:
                // PO -> Order -> GRN -> GRN Item.
                $po = PurchaseOrder::query()
                    ->lockForUpdate()
                    ->findOrFail($source->purchase_order_id);

                $order = Order::query()
                    ->where('purchase_order_id', $po->id)
                    ->lockForUpdate()
                    ->first();

                $grn = GoodsReceipt::query()
                    ->lockForUpdate()
                    ->findOrFail($source->goods_receipt_id);

                $line = GoodsReceiptItem::query()
                    ->lockForUpdate()
                    ->findOrFail($sourceId);

                if (
                    (int) $line->goods_receipt_id !== (int) $grn->id
                    || (int) $grn->purchase_order_id !== (int) $po->id
                    || (int) $line->purchase_order_item_id
                    !== (int) $source->purchase_order_item_id
                ) {
                    throw new AssetRegistrationConflict(
                        'Relasi asal GRN tidak konsisten.'
                    );
                }

                $this->authorize($actor);
                if ($po->company_id !== null) {
                    app(ResolveMaintenanceCompanyScope::class)->requireCompany($actor, (int) $po->company_id);
                }

                // Locking read agar retry melihat batch yang
                // telah di-commit oleh transaksi sebelumnya.
                $prior = DB::table('maintenance_asset_registrations')
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($prior !== null) {
                    if (
                        (int) $prior->registered_by !== (int) $actor->id
                        || (int) $prior->goods_receipt_item_id !== $sourceId
                        || (int) $prior->company_id !== (int) $po->company_id
                        || ! hash_equals(
                            (string) $prior->request_fingerprint,
                            $fingerprint
                        )
                        || $prior->response_payload === null
                    ) {
                        throw new AssetRegistrationConflict(
                            'Idempotency key sudah dipakai untuk permintaan berbeda.'
                        );
                    }

                    return [
                        'replayed' => true,
                        'data' => json_decode(
                            (string) $prior->response_payload,
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        ),
                    ];
                }

                // Hanya GRN confirmed dengan Order aktif.
                if (
                    ! in_array(
                        $po->status,
                        ['sent', 'received_by_supplier'],
                        true
                    )
                    || $order === null
                    || ! in_array(
                        $order->status,
                        ['partially_received', 'completed'],
                        true
                    )
                    || $grn->confirmed_at === null
                    || ! in_array(
                        $grn->status,
                        [
                            'fully_received',
                            'partially_received',
                            'discrepancy',
                        ],
                        true
                    )
                ) {
                    throw new AssetRegistrationConflict(
                        'GRN belum confirmed atau status PO/Order tidak sesuai.'
                    );
                }

                $poItem = PurchaseOrderItem::query()
                    ->lockForUpdate()
                    ->findOrFail($line->purchase_order_item_id);

                if ((int) $poItem->purchase_order_id !== (int) $po->id) {
                    throw new AssetRegistrationConflict(
                        'Baris GRN bukan dari PO terkait.'
                    );
                }

                $item = Item::query()
                    ->lockForUpdate()
                    ->findOrFail($poItem->item_id);

                if (
                    ! $item->is_active
                    || ! $item->is_asset_trackable
                    || $item->item_type !== 'office_asset'
                ) {
                    throw new AssetRegistrationConflict(
                        'SKU belum diizinkan untuk registrasi aset.'
                    );
                }

                // PT pemilik berasal dari PO, bukan request user.
                $company = $po->company_id === null
                    ? null
                    : Company::query()
                        ->lockForUpdate()
                        ->find($po->company_id);

                if ($company === null) {
                    throw new AssetRegistrationConflict(
                        'PT pemilik pada PO belum terverifikasi.'
                    );
                }

                // Penerimaan positif harus memiliki stock movement
                // yang dibuat oleh proses konfirmasi GRN existing.
                if ($grn->company_id === null || ! DB::table('stock_movements')
                    ->where('goods_receipt_item_id', $line->id)
                    ->where('item_id', $item->id)
                    ->where('company_id', $grn->company_id)
                    ->where('movement_type', 'grn_in')
                    ->exists()) {
                    throw new AssetRegistrationConflict(
                        'Audit stok GRN confirmed belum tersedia.'
                    );
                }

                // Hitung menggunakan integer milliunit.
                // Jangan pernah membulatkan kuantitas pecahan.
                $received = StockDecimal::parse(
                    (string) $line->qty_received
                );

                $damaged = StockDecimal::parse(
                    (string) $line->qty_damaged
                );

                $usable = $received - $damaged;

                if (
                    $received <= 0
                    || $damaged > $received
                    || $usable <= 0
                    || $usable % 1000 !== 0
                ) {
                    throw new AssetRegistrationConflict(
                        'Unit baik GRN harus positif dan bilangan bulat.'
                    );
                }

                $usableUnits = intdiv($usable, 1000);

                // Item sudah dikunci. Lock unit fisik dalam urutan ID yang konsisten.
                $selected = OfficeAsset::query()->whereIn('id', $selectedIds)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                if ($selected->count() !== count($selectedIds)) {
                    throw new AssetRegistrationConflict('Unit aset Inventory tidak tersedia.');
                }

                foreach ($units as $unit) {
                    $office = $selected->get($unit['office_asset_id']);
                    if ($office !== null) {
                        app(ResolveMaintenanceCompanyScope::class)->requireCompany($actor, (int) $office->company_id);
                    }
                    if ((int) $office->item_id !== (int) $item->id
                        || $office->source_type !== 'goods_receipt_item'
                        || (int) $office->source_id !== (int) $line->id
                        || (int) $office->source_unit < 1
                        || (int) $office->source_unit > $usableUnits) {
                        throw new AssetRegistrationConflict('Unit Inventory bukan berasal dari baris GRN yang dipilih.');
                    }
                    if (config('asset_integration.conflict_guard_enabled', false)
                        && $unit['serial_number'] !== null
                        && $office->serial_number !== $unit['serial_number']) {
                        throw new AssetRegistrationConflict('Nomor seri harus ditetapkan pada identitas Inventory terlebih dahulu.');
                    }
                    if ($office->serial_number !== null && $unit['serial_number'] !== null
                        && $office->serial_number !== $unit['serial_number']) {
                        throw new AssetRegistrationConflict('Nomor seri berbeda dari identitas aset Inventory.');
                    }
                }

                // Hitung seluruh aset dari baris GRN, termasuk
                // yang sudah berstatus nonaktif.
                $registered = DB::table('maintenance_assets')
                    ->where('source_goods_receipt_item_id', $line->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get([
                        'id',
                        'receipt_unit_ordinal',
                        'office_asset_id',
                    ]);

                $used = $registered->count();

                // Jangan menebak identitas fisik untuk profil lama tanpa tautan.
                if ($registered->contains(static fn ($row): bool => $row->office_asset_id === null)) {
                    throw new AssetRegistrationConflict('Terdapat aset Maintenance lama yang belum direkonsiliasi.');
                }

                if (DB::table('maintenance_assets')->whereIn('office_asset_id', $selectedIds)
                    ->lockForUpdate()->first(['id']) !== null) {
                    throw new AssetRegistrationConflict('Unit Inventory sudah memiliki profil Maintenance.');
                }

                $quantity = count($units);

                if ($used + $quantity > $usableUnits) {
                    throw new AssetRegistrationConflict(
                        'Kuota unit baik pada GRN tidak mencukupi.'
                    );
                }

                // Nomor urut per PT harus menggunakan row lock.
                $sequence = DB::table('maintenance_asset_sequences')
                    ->where('company_id', $company->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    $sequence === null
                    || ! is_string($sequence->prefix)
                    || preg_match(
                        '/\A[A-Z][A-Z0-9]{1,9}\z/D',
                        $sequence->prefix
                    ) !== 1
                ) {
                    throw new AssetRegistrationConflict(
                        'Prefix nomor aset PT belum dikonfigurasi.'
                    );
                }

                if (
                    (int) $sequence->last_sequence
                    > PHP_INT_MAX - $quantity
                ) {
                    throw new AssetRegistrationConflict(
                        'Nomor urut aset PT telah mencapai batas.'
                    );
                }

                $now = now();

                // Batch dan semua unit dibuat dalam satu transaksi.
                $batchId = DB::table(
                    'maintenance_asset_registrations'
                )->insertGetId([
                    'company_id' => $company->id,
                    'goods_receipt_item_id' => $line->id,
                    'registered_by' => $actor->id,
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'unit_count' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $newAssets = [];
                $nextSequence = (int) $sequence->last_sequence;

                foreach ($units as $unit) {
                    $nextSequence++;
                    $office = $selected->get($unit['office_asset_id']);
                    if ($office !== null) {
                        app(ResolveMaintenanceCompanyScope::class)->requireCompany($actor, (int) $office->company_id);
                    }
                    // Kode fisik tetap milik Inventory; counter GA hanya nomor internal.
                    $code = $office->asset_code;

                    $assetId = DB::table(
                        'maintenance_assets'
                    )->insertGetId([
                        'maintenance_asset_registration_id' => $batchId,

                        'company_id' => $company->id,
                        'sequence_number' => $nextSequence,
                        'asset_code' => $code,

                        'asset_name' => $unit['asset_name'],
                        'asset_type' => $unit['asset_type'],
                        'serial_number' => $office->serial_number ?? $unit['serial_number'],

                        'office_asset_id' => $office->id,
                        'item_id' => $item->id,
                        'source_goods_receipt_item_id' => $line->id,
                        'receipt_unit_ordinal' => (int) $office->source_unit,

                        'registration_source' => 'confirmed_grn',
                        'registered_by' => $actor->id,
                        'registered_at' => $now,
                        'is_active' => true,

                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $newAssets[] = [
                        'id' => $assetId,
                        'office_asset_id' => (int) $office->id,
                        'asset_code' => $code,
                        'asset_name' => $unit['asset_name'],
                    ];
                }

                DB::table('maintenance_asset_sequences')
                    ->where('company_id', $company->id)
                    ->update([
                        'last_sequence' => $nextSequence,
                        'updated_at' => $now,
                    ]);

                // Simpan snapshot response untuk retry yang stabil.
                $data = [
                    'registration_id' => $batchId,
                    'source' => 'confirmed_grn',
                    'goods_receipt_item_id' => (int) $line->id,
                    'company_id' => (int) $company->id,
                    'registered_count' => $quantity,
                    'registered_units' => $used + $quantity,
                    'remaining_units' => $usableUnits - $used - $quantity,
                    'assets' => $newAssets,
                ];

                DB::table('maintenance_asset_registrations')
                    ->where('id', $batchId)
                    ->update([
                        'response_payload' => json_encode(
                            $data,
                            JSON_THROW_ON_ERROR
                        ),
                        'updated_at' => $now,
                    ]);

                return [
                    'replayed' => false,
                    'data' => $data,
                ];
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new AssetRegistrationConflict(
                    'Konflik nomor aset/ordinal/idempotensi. Ulangi dengan data terbaru.',
                    0,
                    $exception
                );
            }

            throw $exception;
        }
    }

    private function authorize(User $actor): void
    {
        if (
            ! $actor->is_active
            || ! $actor->hasAnyRole(['super_admin', 'hr'], 'web')
            || ! $actor->can('maintenance.assets.register-from-receipt')
            || ! $actor->can('maintenance.assets.manage-all-companies')
        ) {
            throw new AuthorizationException(
                'Tidak memiliki izin registrasi aset dari GRN.'
            );
        }
    }
}
