<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Item\Actions\DeleteItem;
use App\Domain\Item\Actions\SaveItem;
use App\Domain\Item\Models\Item;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Item\StoreItemRequest;
use App\Http\Requests\V1\Item\UpdateItemRequest;
use App\Http\Resources\Api\V1\ItemResource;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'company_id' => ['sometimes', 'integer', 'exists:companies,id'],
            'search' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer', Rule::exists('categories', 'id')],
            'item_type' => ['sometimes', 'string', Rule::in(['consumable', 'office_asset'])],
            'is_active' => ['sometimes', 'boolean'],
            'is_atk' => ['sometimes', 'boolean'],
            'low_stock' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        $canViewAssets = $request->user()?->can('assets.view') ?? false;
        $query = Item::query()->inInventory()->withStockAlert($companyId)
            ->with('balances.company')->with('category:id,code,name,is_active');
        if ($canViewAssets) {
            $query->with(['assetHolders' => static fn ($holders) => $holders
                ->when($companyId !== null, static fn ($assets) => $assets->where('company_id', $companyId))]);
        }

        if (isset($filters['company_id'])) {
            $query->whereHas('balances', static function (Builder $balance) use ($filters): void {
                $balance->where('company_id', (int) $filters['company_id']);
            });
        }

        if (array_key_exists('is_atk', $filters)) {
            if (filter_var($filters['is_atk'], FILTER_VALIDATE_BOOLEAN)) {
                $query->atk();
            } else {
                $query->whereNot(static fn (Builder $items) => $items->atk());
            }
        }

        if (isset($filters['item_type'])) {
            $query->where('items.item_type', $filters['item_type']);
        }

        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $search = trim($filters['search']);
            $query->where(static function (Builder $q) use ($search, $companyId, $canViewAssets): void {
                $q->where('items.name', 'like', "%{$search}%")
                    ->orWhere('items.sku', 'like', "%{$search}%")
                    ->orWhere('items.specification', 'like', "%{$search}%");
                if ($canViewAssets) {
                    $q->orWhereHas('assets', static fn (Builder $assets) => $assets
                        ->where('status', 'in_use')->where('holder_name', 'like', "%{$search}%")
                        ->when($companyId !== null, static fn (Builder $location) => $location->where('company_id', $companyId)));
                }
            });
        }

        if (isset($filters['category_id'])) {
            $query->where('items.category_id', $filters['category_id']);
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where(
                'items.is_active',
                filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN),
            );
        }

        if (array_key_exists('low_stock', $filters)) {
            if (filter_var($filters['low_stock'], FILTER_VALIDATE_BOOLEAN)) {
                $query->whereRaw(Item::stockExpression(isset($filters['company_id']) ? (int) $filters['company_id'] : null).' <= items.minimum_stock');
            } else {
                $query->whereRaw(Item::stockExpression(isset($filters['company_id']) ? (int) $filters['company_id'] : null).' > items.minimum_stock');
            }
        }

        $page = $query->orderByDesc('items.created_at')->orderByDesc('items.id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success(
            data: $page->getCollection()
                ->map(
                    static fn (Item $item): array => (new ItemResource($item))->toArray($request)
                )->values()->all(),
            message: 'Daftar barang berhasil diambil.',
            meta: [
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
            ],
        );
    }

    public function show(Request $request, Item $item): JsonResponse
    {
        $filters = $request->validate(['company_id' => ['sometimes', 'integer', 'exists:companies,id']]);
        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        $query = Item::query()->inInventory()->withStockAlert($companyId)
            ->with('balances.company')->with('category:id,code,name,is_active');
        if ($request->user()?->can('assets.view')) {
            $query->with(['assetHolders' => static fn ($holders) => $holders
                ->when($companyId !== null, static fn ($assets) => $assets->where('company_id', $companyId))]);
        }
        $item = $query->findOrFail($item->getKey());

        return ApiResponse::success(
            data: (new ItemResource($item))->toArray($request),
            message: 'Detail barang berhasil diambil.',
        );
    }

    public function store(StoreItemRequest $request, SaveItem $action): JsonResponse
    {
        $item = $action->create($request->validated());

        return ApiResponse::success(
            data: (new ItemResource($item))->toArray($request),
            message: 'Barang berhasil dibuat.',
            status: 201,
        );
    }

    public function update(
        UpdateItemRequest $request,
        Item $item,
        SaveItem $action,
    ): JsonResponse {
        $updated = $action->update($item, $request->validated());

        return ApiResponse::success(
            data: (new ItemResource($updated))->toArray($request),
            message: 'Barang berhasil diperbarui.',
        );
    }

    public function destroy(Item $item, DeleteItem $action): JsonResponse
    {
        if (! $action->execute($item)) {
            return ApiResponse::error(
                'Barang tidak dapat dihapus karena memiliki saldo stok atau riwayat transaksi.',
                409,
            );
        }

        return ApiResponse::success(
            data: null,
            message: 'Barang berhasil dihapus.',
        );
    }
}
