<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\RecordOperationalReminder;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class RecordOperationalReminderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $profile = $this->route('profile');

        return $profile instanceof MaintenanceVehicleProfile && Gate::allows('recordReminder', $profile);
    }

    public function rules(): array
    {
        return RecordOperationalReminder::rules();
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
