<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Item\Models\Item;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OperationalTableSearch
{
    private const LABELS = [
        'draft' => 'Draft',
        'pending' => 'Menunggu',
        'pending_approval' => 'Menunggu persetujuan',
        'approved' => 'Disetujui',
        'sent' => 'Dikirim',
        'received_by_supplier' => 'Dikonfirmasi supplier',
        'received_by_employee' => 'Diterima karyawan',
        'rejected' => 'Ditolak',
        'cancelled' => 'Dibatalkan',
        'confirmed' => 'Dikonfirmasi',
        'partially_received' => 'Diterima sebagian',
        'fully_received' => 'Diterima penuh',
        'discrepancy' => 'Ada selisih',
        'completed' => 'Selesai',
        'requested' => 'Diminta',
        'preparing' => 'Disiapkan',
        'unpaid' => 'Belum dibayar',
        'partially_paid' => 'Dibayar sebagian',
        'pending_verification' => 'Menunggu verifikasi',
        'paid' => 'Lunas',
        'overdue' => 'Jatuh tempo',
        'verified' => 'Terverifikasi',
        'not_uploaded' => 'Belum diunggah',
        'uploaded' => 'Sudah diunggah',
        'received' => 'Diterima',
        'adjustment' => 'Penyesuaian',
        'grn_in' => 'Stok masuk',
        'distribution_out' => 'Stok keluar',
        'transfer_out' => 'Transfer keluar',
        'transfer_in' => 'Transfer masuk',
        'asset_assign' => 'Aset diserahkan',
        'asset_return' => 'Aset dikembalikan',
        'asset_condition' => 'Kondisi aset diperbarui',
        'allocation_out' => 'Stok lama dipetakan',
        'allocation_in' => 'Stok lama ditetapkan ke PT',
        'low_stock' => 'Stok menipis',
        'normal_stock' => 'Tersedia',
        'overstock' => 'Melebihi maksimum',
        'available' => 'Tersedia',
        'in_use' => 'Digunakan',
        'in_transit' => 'Dalam perjalanan',
        'damaged' => 'Rusak',
        'good' => 'Baik',
        'fair' => 'Cukup baik',
        'consumable' => 'Barang Habis Pakai',
        'office_asset' => 'Aset Kantor',
    ];

    public const STATUSES = [
        'purchase-orders' => [
            'draft',
            'pending_approval',
            'approved',
            'sent',
            'received_by_supplier',
            'rejected',
            'cancelled',
        ],
        'orders' => [
            'pending',
            'confirmed',
            'partially_received',
            'completed',
            'cancelled',
        ],
        'goods-receipts' => [
            'pending',
            'fully_received',
            'partially_received',
            'discrepancy',
        ],
        'invoices' => [
            'unpaid',
            'partially_paid',
            'pending_verification',
            'paid',
            'overdue',
        ],
        'payments' => [
            'pending_verification',
            'verified',
            'rejected',
        ],
        'documents' => [
            'not_uploaded',
            'uploaded',
            'sent',
            'received',
            'verified',
        ],
        'distributions' => [
            'requested',
            'approved',
            'preparing',
            'sent',
            'completed',
            'received_by_employee',
            'cancelled',
        ],
        'stock-movements' => [
            'adjustment',
            'grn_in',
            'distribution_out',
            'transfer_out',
            'transfer_in',
            'asset_assign',
            'asset_return',
            'asset_condition',
            'allocation_out',
            'allocation_in',
        ],
        'inventory-transfers' => [
            'draft',
            'sent',
            'received',
            'cancelled',
        ],
        'items' => [
            'low_stock',
            'normal_stock',
            'overstock',
        ],
        'assets' => [
            'available',
            'in_transit',
            'in_use',
            'damaged',
        ],
    ];

    public static function apply(
        Request $request,
        Builder $query,
        string $module,
        ?int $companyId = null,
    ): void {
        $statuses = self::STATUSES[$module]
            ?? throw new \InvalidArgumentException('Unknown table module.');

        $filters = $request->validate([
            'table_q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'table_status' => ['sometimes', Rule::in($statuses)],
        ]);

        $search = trim((string) ($filters['table_q'] ?? ''));
        $status = $filters['table_status'] ?? null;

        if ($search === '' && $status === null) {
            return;
        }

        $table = $query->getModel()->getTable();

        $statusExpression = match ($module) {
            'invoices' => self::invoiceStatusExpression(),
            'items' => self::stockStatusExpression($companyId),
            'stock-movements' => $table.'.movement_type',
            default => $table.'.status',
        };

        if ($status !== null) {
            $query->whereRaw(
                "({$statusExpression}) = ?",
                [$status],
            );
        }

        if ($search === '') {
            return;
        }

        $pattern = '%'.strtr($search, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_',
        ]).'%';

        $query->where(function (Builder $where) use (
            $request,
            $module,
            $companyId,
            $search,
            $pattern,
            $statuses,
            $statusExpression,
        ): void {
            $where->whereRaw('1 = 0');

            self::searchFields(
                $where,
                $request,
                $module,
                $companyId,
                $pattern,
            );

            $labels = self::LABELS;

            if ($module === 'purchase-orders') {
                $labels['sent'] = 'Dikirim ke supplier';
            }

            if ($module === 'orders') {
                $labels['confirmed'] = 'Dikonfirmasi supplier';
                $labels['completed'] = 'Barang selesai diterima';
            }

            foreach ($statuses as $value) {
                if (
                    self::matches($search, $labels[$value] ?? $value)
                    || self::matches($search, $value)
                ) {
                    $where->orWhereRaw(
                        "({$statusExpression}) = ?",
                        [$value],
                    );
                }
            }

            if ($module === 'purchase-orders') {
                foreach (
                    [
                        'pending' => 'Menunggu HR',
                        'approved' => 'Disetujui',
                        'rejected' => 'Ditolak',
                    ] as $value => $label
                ) {
                    if (self::matches($search, $label)) {
                        $where->orWhereHas(
                            'cancellation',
                            fn (Builder $cancellation) => $cancellation
                                ->where('purchase_order_cancellations.status', $value),
                        );
                    }
                }
            }

            if ($module === 'orders') {
                self::searchOrderInvoiceStatus($where, $search);
            }

            if ($module === 'assets') {
                foreach (['good', 'fair', 'damaged'] as $condition) {
                    if (self::matches($search, $labels[$condition])) {
                        $where->orWhere('condition', $condition);
                    }
                }
            }

            if ($module === 'items') {
                foreach (['consumable', 'office_asset'] as $type) {
                    if (self::matches($search, $labels[$type])) {
                        $where->orWhere('items.item_type', $type);
                    }
                }

                if (self::matches($search, 'Aktif')) {
                    $where->orWhere('items.is_active', true);
                }

                if (self::matches($search, 'Nonaktif')) {
                    $where->orWhere('items.is_active', false);
                }
            }
        });
    }

    private static function searchFields(
        Builder $query,
        Request $request,
        string $module,
        ?int $companyId,
        string $pattern,
    ): void {
        switch ($module) {
            case 'purchase-orders':
                self::like($query, [
                    'po_number',
                    'supplier_name_snapshot',
                    'supplier_code_snapshot',
                    'requested_for_employee_name_snapshot',
                    'requested_for_department_name_snapshot',
                    self::date('order_date'),
                    self::money('total_amount'),
                ], $pattern);

                $query->orWhere(function (Builder $fallback) use ($pattern): void {
                    $fallback->whereNull('requested_for_employee_name_snapshot')
                        ->whereHas('employee', fn (Builder $employee) => $employee->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
                });

                break;

            case 'orders':
                self::like($query, [
                    self::dateTimeDate('created_at'),
                ], $pattern);

                self::related($query, 'purchaseOrder', [
                    'po_number',
                    'supplier_name_snapshot',
                    self::money('total_amount'),
                ], $pattern);

                break;

            case 'goods-receipts':
                self::like($query, [
                    'grn_number',
                    self::date('received_date'),
                ], $pattern);

                self::related($query, 'purchaseOrder', [
                    'po_number',
                ], $pattern);

                break;

            case 'invoices':
                self::like($query, [
                    'invoice_number',
                    self::money('total_amount'),
                    self::money(self::paymentAmount('verified')),
                ], $pattern);

                self::related($query, 'supplier', ['name'], $pattern);

                break;

            case 'payments':
                self::like($query, [
                    'payment_number',
                    self::money('amount'),
                ], $pattern);

                self::related($query, 'invoice', [
                    'invoice_number',
                ], $pattern);

                self::related($query, 'invoice.supplier', [
                    'name',
                ], $pattern);

                break;

            case 'documents':
                self::like($query, [
                    'document_number',
                    'document_type',
                    self::date('document_date'),
                ], $pattern);

                self::related($query, 'supplier', ['name'], $pattern);

                break;

            case 'distributions':
                self::like($query, [
                    'distribution_number',
                    'transaction_number',
                    'recipient_name_snapshot',
                    self::dateTimeDate('requested_at'),
                ], $pattern);

                $query->orWhere(function (Builder $fallback) use ($pattern): void {
                    $fallback->whereNull('recipient_name_snapshot')
                        ->whereHas('employee', fn (Builder $employee) => $employee->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
                });

                break;

            case 'stock-movements':
                self::like($query, [
                    self::dateTimeDate('created_at'),
                    self::dateTime('created_at'),
                    self::quantity('quantity_change'),
                    self::quantity('balance_before'),
                    self::quantity('balance_after'),
                ], $pattern);

                self::related($query, 'item', [
                    'sku',
                    'name',
                    'unit',
                ], $pattern);

                self::related($query, 'company', ['name'], $pattern);

                break;

            case 'inventory-transfers':
                self::like($query, [
                    'transfer_number',
                    self::date('transfer_date'),
                ], $pattern);

                self::related($query, 'fromCompany', ['name'], $pattern);
                self::related($query, 'toCompany', ['name'], $pattern);

                break;

            case 'assets':
                self::like($query, [
                    'asset_code',
                    'holder_name',
                ], $pattern);

                self::related($query, 'item', [
                    'sku',
                    'name',
                    'specification',
                ], $pattern);

                self::related($query, 'company', ['name'], $pattern);

                break;

            case 'items':
                self::like($query, [
                    'items.sku',
                    'items.name',
                    'items.specification',
                    'items.unit',
                    self::quantity(Item::stockExpression($companyId)),
                    self::quantity('items.stock_quantity'),
                    self::quantity('items.minimum_stock'),
                    self::quantity('items.maximum_stock'),
                    self::money('items.reference_price'),
                    self::money('items.last_purchase_price'),
                ], $pattern);

                self::related($query, 'category', ['name'], $pattern);

                if ($request->user()?->can('assets.view')) {
                    $query->orWhereHas('assets', function (Builder $asset) use (
                        $pattern,
                        $companyId,
                    ): void {
                        $asset->where('status', 'in_use')
                            ->when(
                                $companyId !== null,
                                fn (Builder $location) => $location
                                    ->where('company_id', $companyId),
                            )
                            ->where(function (Builder $holder) use ($pattern): void {
                                $holder->whereRaw(
                                    "holder_name LIKE ? ESCAPE '!'",
                                    [$pattern],
                                )->orWhereHas(
                                    'company',
                                    fn (Builder $company) => $company
                                        ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]),
                                );
                            });
                    });
                }

                break;
        }
    }

    private static function searchOrderInvoiceStatus(
        Builder $query,
        string $search,
    ): void {
        if (self::matches($search, 'Sudah diunggah')) {
            $query->orWhereHas('purchaseOrder', function (Builder $po): void {
                $po->where(function (Builder $invoice): void {
                    $invoice->whereNotNull('invoice_file_path')
                        ->orHas('legacyInvoiceDocument');
                });
            });
        }

        if (self::matches($search, 'Belum diunggah')) {
            $query->orWhereHas('purchaseOrder', fn (Builder $po) => $po
                ->whereNull('invoice_file_path')
                ->doesntHave('legacyInvoiceDocument'));
        }
    }

    private static function like(
        Builder $query,
        array $expressions,
        string $pattern,
    ): void {
        foreach ($expressions as $expression) {
            $query->orWhereRaw(
                "({$expression}) LIKE ? ESCAPE '!'",
                [$pattern],
            );
        }
    }

    private static function related(
        Builder $query,
        string $relation,
        array $expressions,
        string $pattern,
    ): void {
        $query->orWhereHas(
            $relation,
            function (Builder $related) use ($expressions, $pattern): void {
                $related->where(function (Builder $fields) use ($expressions, $pattern): void {
                    $fields->whereRaw('1 = 0');
                    self::like($fields, $expressions, $pattern);
                });
            },
        );
    }

    private static function matches(string $search, string $value): bool
    {
        return mb_stripos($value, $search) !== false;
    }

    private static function date(string $column): string
    {
        return "DATE_FORMAT({$column}, '%d/%m/%Y')";
    }

    private static function dateTimeDate(string $column): string
    {
        return "DATE_FORMAT(
            CONVERT_TZ({$column}, '+00:00', '+07:00'),
            '%d/%m/%Y'
        )";
    }

    private static function dateTime(string $column): string
    {
        return "DATE_FORMAT(
            CONVERT_TZ({$column}, '+00:00', '+07:00'),
            '%d/%m/%Y, %H.%i.%s'
        )";
    }

    private static function money(string $column): string
    {
        return "CONCAT('Rp ', FORMAT({$column}, 2, 'de_DE'))";
    }

    private static function quantity(string $column): string
    {
        return "TRIM(
            TRAILING ',' FROM
            TRIM(TRAILING '0' FROM FORMAT({$column}, 3, 'de_DE'))
        )";
    }

    private static function paymentAmount(string $status): string
    {
        return "(SELECT COALESCE(SUM(payments.amount), 0)
            FROM payments
            WHERE payments.invoice_id = invoices.id
              AND payments.deleted_at IS NULL
              AND payments.status = '{$status}')";
    }

    private static function invoiceStatusExpression(): string
    {
        $paid = self::paymentAmount('verified');
        $pending = self::paymentAmount('pending_verification');
        $today = now('Asia/Bangkok')->toDateString();

        return "CASE
            WHEN {$paid} >= invoices.total_amount THEN 'paid'
            WHEN invoices.due_date IS NOT NULL
                AND invoices.due_date < '{$today}' THEN 'overdue'
            WHEN {$pending} > 0 THEN 'pending_verification'
            WHEN {$paid} > 0 THEN 'partially_paid'
            ELSE 'unpaid'
        END";
    }

    private static function stockStatusExpression(?int $companyId): string
    {
        $stock = Item::stockExpression($companyId);

        return "CASE
            WHEN {$stock} <= items.minimum_stock THEN 'low_stock'
            WHEN {$stock} > items.maximum_stock THEN 'overstock'
            ELSE 'normal_stock'
        END";
    }
}
