<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\PublishPreventiveReminderConfig;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class PublishPreventiveReminderConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('managePreventiveReminderConfig', MaintenanceVehicleProfile::class);
    }

    public function rules(): array
    {
        return PublishPreventiveReminderConfig::rules();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys($this->all()) as $field) {
                if (! array_key_exists($field, $this->rules())) {
                    $validator->errors()->add($field, 'Field ini tidak boleh dikirim.');
                }
            }
            if ($this->query() !== []) {
                $validator->errors()->add('query', 'Publikasi hanya menerima parameter pada request body.');
            }
        }];
    }
}
