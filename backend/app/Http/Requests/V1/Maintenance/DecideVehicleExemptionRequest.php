<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\SaveVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class DecideVehicleExemptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('exemption') instanceof MaintenanceVehicleExemption && Gate::allows('decide', $this->route('exemption'));
    }

    public function rules(): array
    {
        return SaveVehicleExemption::decisionRules();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys($this->all()) as $key) {
                if (! array_key_exists($key, $this->rules())) {
                    $validator->errors()->add($key, 'Field ini tidak boleh dikirim.');
                }
            }
        }];
    }
}
