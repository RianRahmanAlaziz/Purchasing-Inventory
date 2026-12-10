<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\DecideServiceEvidence;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

final class DecideServiceEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $submission = $this->route('submission');

        return $submission instanceof MaintenanceServiceSubmission
            && Gate::allows('viewServiceHistory', MaintenanceVehicleProfile::class)
            && Gate::allows('decideServiceEvidence', $submission->plan->vehicleProfile)
            && (int) $submission->submitted_by !== (int) $this->user()->id;
    }

    public function rules(): array
    {
        return DecideServiceEvidence::rules();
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
