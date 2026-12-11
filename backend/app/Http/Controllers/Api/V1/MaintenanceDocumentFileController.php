<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\AccessMaintenanceDocumentFile;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceDocumentFileEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\UploadMaintenanceDocumentFileRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class MaintenanceDocumentFileController extends Controller
{
    public function store(UploadMaintenanceDocumentFileRequest $request, MaintenanceDocumentVersion $version, AccessMaintenanceDocumentFile $action): JsonResponse
    {
        try {
            $result = $action->upload((int) $version->id, $request->file('file'), $request->user());

            return ApiResponse::success($this->metadata($result['row']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (MaintenanceDocumentFileException $exception) {
            return $this->failure($exception);
        }
    }

    public function download(Request $request, MaintenanceDocumentVersion $version, AccessMaintenanceDocumentFile $action): Response
    {
        Gate::authorize('downloadDocumentFile', $version->requirement->vehicleProfile);
        // Laravel GET routes also match HEAD; do not prepare file bytes or
        // produce a download audit for HEAD requests.
        abort_unless($request->isMethod('GET'), 405, '', ['Allow' => 'GET']);
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Download tidak menerima parameter query.']]);
        }
        try {
            return $action->download((int) $version->id, $request->user());
        } catch (MaintenanceDocumentFileException $exception) {
            return $this->failure($exception);
        }
    }

    public function events(Request $request, MaintenanceDocumentVersion $version): JsonResponse
    {
        // Access history includes actor IDs, so require download permission,
        // not just the metadata view permission.
        Gate::authorize('downloadDocumentFile', $version->requirement->vehicleProfile);
        $rules = [
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'event' => ['sometimes', Rule::in(['uploaded', 'download_authorized', 'download_failed'])],
        ];
        foreach (array_keys($request->query()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Filter tidak didukung.']]);
            }
        }
        $filters = Validator::make($request->query(), $rules)->validate();
        $file = $version->file()->first();
        if ($file === null) {
            return $this->failure(new MaintenanceDocumentFileException('file_missing', 404, 'Berkas tidak tersedia.'));
        }
        $query = $file->events();
        if (isset($filters['event'])) {
            $query->where('event', $filters['event']);
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(fn (MaintenanceDocumentFileEvent $event) => [
            'id' => $event->id, 'file_id' => $event->file_id, 'actor_id' => $event->actor_id,
            'event' => $event->event, 'reason_code' => $event->reason_code,
            'created_at' => $event->created_at->toIso8601String(),
        ])->values()->all(), meta: [
            'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta',
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function metadata(MaintenanceDocumentFile $row): array
    {
        return [
            'id' => $row->id, 'requirement_id' => $row->requirement_id,
            'document_version_id' => $row->document_version_id,
            'mime_type' => $row->mime_type, 'size_bytes' => $row->size_bytes,
            'uploaded_by' => $row->uploaded_by, 'created_at' => $row->created_at->toIso8601String(),
        ];
    }

    private function failure(MaintenanceDocumentFileException $exception): JsonResponse
    {
        return ApiResponse::error($exception->getMessage(), $exception->httpStatus,
            ['reason_code' => $exception->reasonCode])->header('Cache-Control', 'private, no-store');
    }
}
