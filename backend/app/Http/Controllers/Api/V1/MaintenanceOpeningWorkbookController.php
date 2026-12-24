<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Domain\Maintenance\Import\ImportOpeningAssets;
use App\Domain\Maintenance\Import\OpeningAssetWorkbook;
use App\Domain\Maintenance\Queries\ExportMaintenanceAssets;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class MaintenanceOpeningWorkbookController extends Controller
{
    public function template(Request $request, ImportOpeningAssets $action, OpeningAssetWorkbook $workbook): BinaryFileResponse
    {
        $action->authorize($request->user());

        return $this->download($workbook->template($request->user()), 'template-opening-asset.xlsx');
    }

    public function preview(Request $request, ImportOpeningAssets $action): JsonResponse
    {
        $action->authorize($request->user());
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xlsx']]);

        return ApiResponse::success($action->preview($request->file('file'), $request->user()));
    }

    public function store(Request $request, ImportOpeningAssets $action): JsonResponse
    {
        $action->authorize($request->user());
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx'],
            'file_sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        try {
            $result = $action->execute($request->file('file'), $data['file_sha256'], $data['idempotency_key'], $request->user());

            return ApiResponse::success($result, $result['created_count'].' aset berhasil diimpor.', $result['replayed'] ? 200 : 201);
        } catch (AssetRegistrationConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function export(Request $request, ExportMaintenanceAssets $action): BinaryFileResponse
    {
        $filters = $request->validate([
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'location_company_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:100'],
            'asset_type' => ['sometimes', Rule::in(array_keys(OpeningAssetWorkbook::TYPES))],
            'is_active' => ['sometimes', 'boolean'],
            'without_vehicle_profile' => ['sometimes', 'boolean'],
        ]);

        return $this->download($action->create($filters, $request->user()), 'master-aset.xlsx');
    }

    private function download(string $path, string $filename): BinaryFileResponse
    {
        return response()->download($path, $filename, [
            'Content-Type' => OpeningAssetWorkbook::MIME, 'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }
}
