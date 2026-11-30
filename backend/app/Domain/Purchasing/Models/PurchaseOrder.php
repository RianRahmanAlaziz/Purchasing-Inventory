<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Models;

use App\Domain\Employee\Models\Department;
use App\Domain\Employee\Models\Employee;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

final class PurchaseOrder extends Model
{
    use SoftDeletes;

    public const CANCELLABLE_STATUSES = ['draft', 'pending_approval', 'approved'];

    protected $fillable = [
        'po_number', 'supplier_id', 'requested_for_employee_id',
        'requested_for_department_id', 'created_by',
        'requested_for_employee_name_snapshot', 'requested_for_department_name_snapshot',
        'supplier_name_snapshot', 'supplier_code_snapshot',
        'order_date', 'expected_date', 'status', 'subtotal',
        'tax_addition_total', 'tax_withholding_total', 'total_amount',
        'approval_basis_amount', 'approval_threshold_amount',
        'requires_gm_approval', 'submitted_at', 'approved_at',
        'rejected_at', 'rejection_reason', 'sent_at',
        'supplier_confirmed_at', 'cancelled_at', 'notes',
        'company_id', 'company_snapshot', 'supplier_address_snapshot', 'discount_total', 'tax_scope',
    ];

    protected function casts(): array
    {
        return [
            'company_snapshot' => 'array',
            'discount_total' => 'decimal:2',
            'order_date' => 'date:Y-m-d',
            'expected_date' => 'date:Y-m-d',
            'subtotal' => 'decimal:2',
            'tax_addition_total' => 'decimal:2',
            'tax_withholding_total' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'approval_basis_amount' => 'decimal:2',
            'approval_threshold_amount' => 'decimal:2',
            'requires_gm_approval' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'sent_at' => 'datetime',
            'supplier_confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->hasRole('general_manager') && ! $actor->hasAnyRole(['hr', 'super_admin'])) {
            $query->whereRelation('approvals', 'role_name', 'general_manager');
        }

        return $query;
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_for_employee_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'requested_for_department_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function legacyInvoiceDocument(): HasOne
    {
        return $this->hasOne(Invoice::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->whereNotNull('file_path'));
    }

    /** @return array{path: ?string, name: ?string} */
    public function invoiceFile(): array
    {
        if ($this->invoice_file_path !== null) {
            return ['path' => $this->invoice_file_path, 'name' => $this->invoice_file_name];
        }

        // Berkas pada tagihan lama tetap dapat dibaca sampai diganti melalui PO.
        $legacy = $this->legacyInvoiceDocument;

        return ['path' => $legacy?->file_path, 'name' => $legacy?->file_name];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /** A partial, damaged or pending receipt must not hide the remaining purchase. */
    public function scopeWithOutstandingReceipt(Builder $query): Builder
    {
        return $query->whereExists(function ($lines): void {
            $lines->selectRaw('1')->from('purchase_order_items as receivable_line')
                ->whereColumn('receivable_line.purchase_order_id', 'purchase_orders.id')
                ->where('receivable_line.quantity', '>', function ($received): void {
                    $received->selectRaw('COALESCE(SUM(receivable_gri.qty_received - receivable_gri.qty_damaged), 0)')
                        ->from('goods_receipt_items as receivable_gri')
                        ->join('goods_receipts as receivable_gr', 'receivable_gr.id', '=', 'receivable_gri.goods_receipt_id')
                        ->whereColumn('receivable_gri.purchase_order_item_id', 'receivable_line.id')
                        ->whereNotNull('receivable_gr.confirmed_at')
                        ->whereIn('receivable_gr.status', ['fully_received', 'partially_received', 'discrepancy']);
                });
        });
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(PurchaseOrderTax::class);
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(PurchaseOrderApproval::class)
            ->with('decider:id,name')
            ->orderBy('step_order');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PurchaseOrderEvent::class)->orderBy('id');
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(PurchaseOrderCancellation::class);
    }

    public function cancellation(): HasOne
    {
        return $this->hasOne(PurchaseOrderCancellation::class)->latestOfMany()->with(['requester:id,name', 'decider:id,name']);
    }

    public function hasPendingCancellation(): bool
    {
        return $this->cancellations()->where('status', 'pending')->exists();
    }

    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }
}
