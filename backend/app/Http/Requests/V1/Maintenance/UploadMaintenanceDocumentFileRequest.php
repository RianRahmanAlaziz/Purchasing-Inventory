<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class UploadMaintenanceDocumentFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $version = $this->route('version');

        return $version instanceof MaintenanceDocumentVersion
            && Gate::allows('uploadDocumentFile', $version->requirement->vehicleProfile)
            && (int) $version->submitted_by === (int) $this->user()->id;
    }

    public function rules(): array
    {
        return ['file' => ['required', 'file', 'max:'.(MaintenanceDocumentFile::MAX_BYTES / 1024)]];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys($this->all()) as $key) {
                if ($key !== 'file') {
                    $validator->errors()->add($key, 'Field ini tidak boleh dikirim.');
                }
            }
            if ($this->query() !== []) {
                $validator->errors()->add('query', 'Upload hanya menerima file pada request body.');
            }
        }];
    }
}
