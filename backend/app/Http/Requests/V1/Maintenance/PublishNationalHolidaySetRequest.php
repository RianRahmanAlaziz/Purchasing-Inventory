<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class PublishNationalHolidaySetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', MaintenanceNationalHolidaySet::class);
    }

    public function rules(): array
    {
        return OperationalCalendarInput::holidayRules();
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
