<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Queries;

use App\Domain\Purchasing\Actions\PurchaseOrderWorkflow;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class PurchaseOrderListQuery
{
    /**
     * @return Builder<PurchaseOrder>
     */
    public function build(
        User $actor,
        array $filters,
        bool $approvalsOnly = false,
    ): Builder {
        $summary = ($filters['view'] ?? 'full') === 'summary';

        $query = PurchaseOrder::query()
            ->visibleTo($actor)
            ->with([
                'approvals.decider:id,name',
                'order',
                'employee:id,name',
                'department:id,name',
                'cancellation.requester:id,name',
                'cancellation.decider:id,name',
                'legacyInvoiceDocument',
            ]);

        if ($summary) {
            $this->selectSummaryColumns($query);
        } else {
            $query->with([
                'items',
                'taxes',
            ]);
        }

        if ($approvalsOnly) {
            $query->where(function (Builder $orders): void {
                $orders->has('approvals')
                    ->orHas('cancellations');
            });

            if (($filters['scope'] ?? 'all') === 'mine') {
                $this->applyActionableScope($query, $actor);
            }
        }

        $this->applyFilters($query, $filters, $approvalsOnly);

        return $query->orderByDesc('purchase_orders.id');
    }

    private function selectSummaryColumns(Builder $query): void
    {
        $query->select([
            'purchase_orders.id',
            'purchase_orders.po_number',
            'purchase_orders.status',
            'purchase_orders.supplier_id',
            'purchase_orders.supplier_name_snapshot',
            'purchase_orders.supplier_code_snapshot',
            'purchase_orders.supplier_address_snapshot',
            'purchase_orders.company_id',
            'purchase_orders.tax_scope',
            'purchase_orders.created_by',
            'purchase_orders.requested_for_employee_id',
            'purchase_orders.requested_for_employee_name_snapshot',
            'purchase_orders.requested_for_department_id',
            'purchase_orders.requested_for_department_name_snapshot',
            'purchase_orders.order_date',
            'purchase_orders.expected_date',
            'purchase_orders.subtotal',
            'purchase_orders.discount_total',
            'purchase_orders.tax_addition_total',
            'purchase_orders.tax_withholding_total',
            'purchase_orders.total_amount',
            'purchase_orders.approval_basis_amount',
            'purchase_orders.approval_threshold_amount',
            'purchase_orders.requires_gm_approval',
            'purchase_orders.notes',
            'purchase_orders.submitted_at',
            'purchase_orders.approved_at',
            'purchase_orders.sent_at',
            'purchase_orders.supplier_confirmed_at',
            'purchase_orders.invoice_file_path',
            'purchase_orders.invoice_file_name',
        ]);

        // Hilangkan logo sebelum data dikirim dari MySQL ke PHP.
        // Snapshot asli di database tidak diubah.
        $query->selectRaw(
            "JSON_REMOVE(purchase_orders.company_snapshot, '$.logo') AS company_snapshot"
        );
    }

    private function applyFilters(
        Builder $query,
        array $filters,
        bool $approvalsOnly,
    ): void {
        if (isset($filters['status'])) {
            $this->applyStatusFilter(
                $query,
                $filters['status'],
                $approvalsOnly
                    && ($filters['view'] ?? 'full') === 'summary',
            );
        }

        if (isset($filters['supplier_id'])) {
            $query->where(
                'purchase_orders.supplier_id',
                $filters['supplier_id'],
            );
        }

        if (isset($filters['company_id'])) {
            $query->where(
                'purchase_orders.company_id',
                $filters['company_id'],
            );
        }

        if (! empty($filters['without_goods_receipts'])) {
            $query->withOutstandingReceipt();
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $this->applySearch($query, $search);
        }
    }

    private function applyStatusFilter(
        Builder $query,
        string $status,
        bool $effectiveApprovalStatus,
    ): void {
        // Pertahankan filter status API lama.
        if (! $effectiveApprovalStatus) {
            $query->where('purchase_orders.status', $status);

            return;
        }

        // Pada halaman Persetujuan, pembatalan yang menunggu
        // keputusan HR juga dihitung sebagai pending approval.
        if ($status === 'pending_approval') {
            $query->where(function (Builder $orders): void {
                $orders
                    ->where('purchase_orders.status', 'pending_approval')
                    ->orWhereHas('cancellation', function (Builder $cancellation): void {
                        $cancellation->where('status', 'pending');
                    });
            });

            return;
        }

        $query->where('purchase_orders.status', $status)
            ->whereDoesntHave('cancellation', function (Builder $cancellation): void {
                $cancellation->where('status', 'pending');
            });
    }

    private function applySearch(
        Builder $query,
        string $search,
    ): void {
        $keyword = '%'.$search.'%';

        $query->where(function (Builder $orders) use ($keyword): void {
            $orders
                ->whereLike('purchase_orders.po_number', $keyword)
                ->orWhereLike('purchase_orders.supplier_name_snapshot', $keyword)
                ->orWhereLike('purchase_orders.supplier_code_snapshot', $keyword)
                ->orWhereLike('purchase_orders.requested_for_employee_name_snapshot', $keyword)
                ->orWhereLike('purchase_orders.requested_for_department_name_snapshot', $keyword)
                ->orWhere(function (Builder $fallback) use ($keyword): void {
                    $fallback
                        ->whereNull('purchase_orders.requested_for_employee_name_snapshot')
                        ->whereHas('employee', function (Builder $employee) use ($keyword): void {
                            $employee->whereLike('name', $keyword);
                        });
                })
                ->orWhere(function (Builder $fallback) use ($keyword): void {
                    $fallback
                        ->whereNull('purchase_orders.requested_for_department_name_snapshot')
                        ->whereHas('department', function (Builder $department) use ($keyword): void {
                            $department->whereLike('name', $keyword);
                        });
                });
        });
    }

    private function applyActionableScope(
        Builder $query,
        User $actor,
    ): void {
        $actorId = (int) $actor->id;

        $canHr = PurchaseOrderWorkflow::canDecide(
            $actor,
            'hr',
            'approve'
        ) || PurchaseOrderWorkflow::canDecide(
            $actor,
            'hr',
            'reject'
        );

        $canGm = PurchaseOrderWorkflow::canDecide(
            $actor,
            'gm',
            'approve'
        ) || PurchaseOrderWorkflow::canDecide(
            $actor,
            'gm',
            'reject'
        );

        $canCancellation = PurchaseOrderWorkflow::canDecideCancellation(
            $actor,
            'approve'
        ) || PurchaseOrderWorkflow::canDecideCancellation(
            $actor,
            'reject'
        );

        if (! $canHr && ! $canGm && ! $canCancellation) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $orders) use (
            $actorId,
            $canHr,
            $canGm,
            $canCancellation,
        ): void {
            $orders->whereRaw('1 = 0');

            if ($canHr || $canGm) {
                $orders->orWhere(function (Builder $approvalOrders) use (
                    $actorId,
                    $canHr,
                    $canGm,
                ): void {
                    $approvalOrders
                        ->where('purchase_orders.status', 'pending_approval')
                        ->where('purchase_orders.created_by', '!=', $actorId)
                        ->whereDoesntHave('cancellations', function (Builder $cancellations): void {
                            $cancellations->where('status', 'pending');
                        })
                        ->where(function (Builder $steps) use (
                            $actorId,
                            $canHr,
                            $canGm,
                        ): void {
                            $steps->whereRaw('1 = 0');

                            if ($canHr) {
                                $steps->orWhereHas(
                                    'approvals',
                                    function (Builder $approval): void {
                                        $approval
                                            ->where('step_order', 1)
                                            ->where('role_name', 'hr')
                                            ->where('status', 'pending');
                                    },
                                );
                            }

                            if ($canGm) {
                                $steps->orWhere(function (Builder $gmOrders) use ($actorId): void {
                                    $gmOrders
                                        ->whereHas('approvals', function (Builder $approval): void {
                                            $approval
                                                ->where('step_order', 2)
                                                ->where('role_name', 'general_manager')
                                                ->where('status', 'pending');
                                        })
                                        ->whereHas('approvals', function (Builder $approval) use ($actorId): void {
                                            $approval
                                                ->where('step_order', 1)
                                                ->where('role_name', 'hr')
                                                ->where('status', 'approved')
                                                ->where('decided_by', '!=', $actorId);
                                        });
                                });
                            }
                        });
                });
            }

            if ($canCancellation) {
                $orders->orWhere(function (Builder $cancellationOrders) use ($actorId): void {
                    $cancellationOrders
                        ->whereIn(
                            'purchase_orders.status',
                            PurchaseOrder::CANCELLABLE_STATUSES,
                        )
                        ->whereHas('cancellation', function (Builder $cancellation) use ($actorId): void {
                            $cancellation
                                ->where('status', 'pending')
                                ->where('requested_by', '!=', $actorId);
                        });
                });
            }
        });
    }
}
