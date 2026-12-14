<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreMaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(
            'create',
            MaintenanceRequest::class
        ) ?? false;
    }

    public function rules(): array
    {
        return CreateLocalMaintenanceRequest::rules();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = array_keys($this->rules());

            foreach (array_keys($this->all()) as $field) {
                if (! in_array($field, $allowed, true)) {
                    $validator->errors()->add(
                        $field,
                        'Field ini tidak boleh dikirim.'
                    );
                }
            }

            $assetId = $this->input('asset_id');

            if ($assetId !== null && ! is_int($assetId)) {
                $validator->errors()->add(
                    'asset_id',
                    'ID aset harus integer.'
                );
            }
        });
    }
}
