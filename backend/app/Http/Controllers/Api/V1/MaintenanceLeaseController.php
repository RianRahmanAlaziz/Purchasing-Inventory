<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ManageMaintenanceLeases;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class MaintenanceLeaseController extends Controller
{
    public function __construct(
        private readonly ManageMaintenanceLeases $action
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->action->index(
            $request->validate([
                'company_id' => ['required', 'integer', 'min:1'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'min:1'],
            ]),
            $request->user()
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireBody($request);

        return $this->receipt(
            $this->action->create($request->all(), $request->user())
        );
    }

    public function show(Request $request, int $lease): JsonResponse
    {
        return ApiResponse::success(
            $this->action->show($lease, $request->user())
        )->header('Cache-Control', 'private, no-store');
    }

    public function due(Request $request): JsonResponse
    {
        return $this->paginated($this->action->due(
            $request->validate([
                'company_id' => ['required', 'integer', 'min:1'],
                'from' => ['sometimes', 'date_format:Y-m-d'],
                'to' => ['sometimes', 'date_format:Y-m-d'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'min:1'],
            ]),
            $request->user()
        ));
    }

    public function monitor(Request $request, int $lease, int $term): JsonResponse
    {
        $this->requireBody($request);

        return $this->receipt($this->action->monitor(
            $lease,
            $term,
            $request->all(),
            $request->user()
        ));
    }

    public function history(Request $request, int $lease, int $term): JsonResponse
    {
        return $this->paginated(
            $this->action->history($lease, $term, $request->user())
        );
    }

    public function upload(Request $request, int $lease): Response
    {
        $this->requireBody($request);

        $data = OperationalCalendarInput::validate($request->all(), [
            'file' => ['required', 'file', 'max:10240'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        try {
            return $this->receipt($this->action->upload(
                $lease,
                $data['file'],
                $data['idempotency_key'],
                $request->user()
            ));
        } catch (MaintenanceDocumentFileException $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                $exception->httpStatus
            )->header('Cache-Control', 'private, no-store');
        }
    }

    public function download(Request $request, int $lease, int $file): Response
    {
        abort_unless($request->isMethod('GET'), 405);

        if ($request->all() !== []) {
            throw ValidationException::withMessages([
                'input' => 'Download tidak menerima parameter tambahan.',
            ]);
        }

        try {
            return $this->action->download($lease, $file, $request->user());
        } catch (MaintenanceDocumentFileException $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                $exception->httpStatus
            )->header('Cache-Control', 'private, no-store');
        }
    }

    private function receipt(array $result): JsonResponse
    {
        return ApiResponse::success(
            $result['data'],
            status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']]
        )->header('Cache-Control', 'private, no-store');
    }

    private function paginated(array $result): JsonResponse
    {
        return ApiResponse::success(
            $result['data'],
            meta: ['pagination' => $result['pagination']]
        )->header('Cache-Control', 'private, no-store');
    }

    private function requireBody(Request $request): void
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages([
                'query' => 'Gunakan request body.',
            ]);
        }
    }
}
