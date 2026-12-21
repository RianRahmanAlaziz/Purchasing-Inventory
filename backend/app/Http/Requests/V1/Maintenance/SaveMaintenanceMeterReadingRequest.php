<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SaveMaintenanceMeterReadingRequest extends FormRequest
{
    private function correcting(): bool
    {
        return $this->route('reading') !== null;
    }

    public function authorize(): bool
    {
        $profile = $this->route('profile');

        return $profile instanceof MaintenanceVehicleProfile
            && Gate::allows($this->correcting() ? 'correctMeter' : 'recordMeter', $profile);
    }

    protected function prepareForValidation(): void
    {
        $at = $this->input('measured_at');
        if (is_string($at) && str_ends_with($at, 'Z')) {
            $this->merge(['measured_at' => substr($at, 0, -1).'+00:00']);
        }
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    public function rules(): array
    {
        $decimal = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D'];

        if ($this->correcting()) {
            return [
                'reading_value' => $decimal,
                'expected_reading_value' => $decimal,
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ];
        }

        return [
            'meter_type' => ['required', 'string', Rule::in(MaintenanceMeterReading::METER_TYPES)],
            'reading_value' => $decimal,
            'measured_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $allowed = $this->correcting()
                    ? ['reading_value', 'expected_reading_value', 'reason']
                    : ['meter_type', 'reading_value', 'measured_at', 'notes'];
                foreach (array_keys($this->all()) as $field) {
                    if (! in_array($field, $allowed, true)) {
                        $validator->errors()->add($field, 'Field ini tidak boleh dikirim.');
                    }
                }
            },
        ];
    }
}
