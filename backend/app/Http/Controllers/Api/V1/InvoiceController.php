<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Actions\SaveFinance;
use App\Domain\Finance\Models\Invoice;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Finance\SaveInvoiceRequest;
use App\Http\Resources\Api\V1\InvoiceResource;
use App\Support\ApiResponse;
use App\Support\OperationalTableSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = Invoice::query()->withBalances();

        OperationalTableSearch::apply(
            $request,
            $query,
            'invoices',
        );

        $page = $query->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success(
            $page->getCollection()
                ->map(fn ($row) => (new InvoiceResource($row))->toArray($request))
                ->all(),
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

    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        return ApiResponse::success((new InvoiceResource(Invoice::query()->withBalances()->findOrFail($invoice->id)))->toArray($request));
    }

    public function store(SaveInvoiceRequest $request, SaveFinance $save): JsonResponse
    {
        $row = $save->invoice($request->validated(), (int) $request->user()->id);

        return ApiResponse::success((new InvoiceResource($row))->toArray($request), 'Tagihan tersimpan.', 201);
    }

    public function update(SaveInvoiceRequest $request, Invoice $invoice, SaveFinance $save): JsonResponse
    {
        $row = $save->invoice($request->validated(), (int) $request->user()->id, $invoice);

        return ApiResponse::success((new InvoiceResource($row))->toArray($request));
    }

    public function destroy(Invoice $invoice, SaveFinance $save): JsonResponse
    {
        $save->deleteInvoice($invoice);

        return ApiResponse::success(null, 'Data dihapus.');
    }

    public function download(Invoice $invoice): StreamedResponse
    {
        $storage = Storage::disk('local');
        abort_unless($invoice->file_path && $storage->exists($invoice->file_path), 404);

        return $storage->download($invoice->file_path, $invoice->file_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
