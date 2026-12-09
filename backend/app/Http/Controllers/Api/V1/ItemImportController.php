<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Item\Actions\ImportItems;
use App\Domain\Item\Import\CreateItemImportTemplate;
use App\Domain\Item\Policies\ItemPolicy;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Item\ImportItemsRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ItemImportController extends Controller
{
    public function template(Request $request, CreateItemImportTemplate $template): BinaryFileResponse
    {
        abort_unless(ItemPolicy::canCreate($request->user()), 403);

        return response()->download($template->create(), 'template-import-stok-barang.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    public function preview(ImportItemsRequest $request, ImportItems $action): JsonResponse
    {
        $data = $request->validated();

        return ApiResponse::success($action->preview($request->file('file'), isset($data['company_id']) ? (int) $data['company_id'] : null, $request->user()),
            'Pratinjau selesai. Periksa baris, kategori, dan PT sebelum menyimpan.');
    }

    public function store(ImportItemsRequest $request, ImportItems $action): JsonResponse
    {
        $data = $request->validated();
        try {
            $result = $action->execute($request->file('file'), isset($data['company_id']) ? (int) $data['company_id'] : null,
                $data['idempotency_key'], $request->user());

            return ApiResponse::success($result, $result['created_count'].' barang berhasil diimpor.', $result['replayed'] ? 200 : 201);
        } catch (StockConflictException $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }
}
