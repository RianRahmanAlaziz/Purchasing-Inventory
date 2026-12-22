<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\Models\StockMovement;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StockMovementResource;
use App\Support\ApiResponse;
use App\Support\OperationalTableSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class StockMovementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'item_id' => ['sometimes', 'integer', Rule::exists('items', 'id')],
            'company_id' => ['sometimes', 'integer', Rule::exists('companies', 'id')],
            'movement_type' => ['sometimes', Rule::in([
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
            ])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = StockMovement::query()->with([
            'item:id,sku,name,unit',
            'company:id,name',
            'fromCompany:id,name',
            'toCompany:id,name',
            'actor:id,name',
            'transferItem.transfer:id,transfer_number',
        ]);

        if (isset($filters['company_id'])) {
            $query->where('company_id', $filters['company_id']);
        }

        if (isset($filters['item_id'])) {
            $query->where('item_id', $filters['item_id']);
        }

        if (isset($filters['movement_type'])) {
            $query->where('movement_type', $filters['movement_type']);
        }

        OperationalTableSearch::apply($request, $query, 'stock-movements');
        $page = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success(
            data: $page->getCollection()->map(
                fn (StockMovement $movement): array => (new StockMovementResource($movement))->toArray($request)
            )->values()->all(),
            message: 'Riwayat mutasi stok berhasil diambil.',
            meta: ['pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]],
        );
    }
}
