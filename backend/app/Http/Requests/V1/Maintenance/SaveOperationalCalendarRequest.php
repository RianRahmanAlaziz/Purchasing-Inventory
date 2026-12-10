<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class SaveOperationalCalendarRequest extends FormRequest
{
    public function authorize(): bool
    {
        $calendar = $this->route('calendar');

        return $calendar instanceof MaintenanceOperationalCalendar
            ? Gate::allows('publish', $calendar)
            : Gate::allows('create', MaintenanceOperationalCalendar::class);
    }

    public function rules(): array
    {
        return OperationalCalendarInput::calendarRules($this->route('calendar') === null);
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
