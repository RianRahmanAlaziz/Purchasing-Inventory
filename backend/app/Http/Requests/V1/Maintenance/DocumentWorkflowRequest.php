<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Maintenance;

use App\Domain\Maintenance\Actions\ManageDocumentRules;
use App\Domain\Maintenance\Actions\ManageDocumentEvidence;
use App\Domain\Maintenance\Actions\ManageDocumentChecks;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/** Shared request for the nine explicit workflow commands, never a generic write route. */
final class DocumentWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        $method = $this->route()->getActionMethod();
        $profile = $this->route('profile');
        $requirement = $this->route('requirement');
        $rule = $this->route('rule');
        $version = $this->route('version');
        $check = $this->route('check');

        [$ability, $subject] = match ($method) {
            'proposeRule' => ['proposeDocumentRule', $profile instanceof MaintenanceVehicleProfile ? $profile : null],
            'submitVersion' => ['submitDocumentEvidence', $requirement instanceof MaintenanceDocumentRequirement ? $requirement->vehicleProfile : null],
            'submitCheck' => ['submitDocumentCheck', $requirement instanceof MaintenanceDocumentRequirement ? $requirement->vehicleProfile : null],
            'approveRule', 'rejectRule' => ['decideDocumentRule', $rule instanceof MaintenanceDocumentRuleVersion ? $rule->requirement->vehicleProfile : null],
            'approveVersion', 'rejectVersion' => ['decideDocumentEvidence', $version instanceof MaintenanceDocumentVersion ? $version->requirement->vehicleProfile : null],
            'approveCheck', 'rejectCheck' => ['decideDocumentCheck', $check instanceof MaintenanceDocumentCheck ? $check->requirement->vehicleProfile : null],
            default => [null, null],
        };
        if ($ability === null || $subject === null || ! Gate::allows($ability, $subject)) {
            return false;
        }
        if (in_array($method, ['approveRule', 'rejectRule'], true) && (int) $rule->proposed_by === (int) $this->user()->id) {
            return false;
        }
        if (in_array($method, ['approveVersion', 'rejectVersion'], true) && (int) $version->submitted_by === (int) $this->user()->id) {
            return false;
        }
        if (in_array($method, ['approveCheck', 'rejectCheck'], true) && (int) $check->checked_by === (int) $this->user()->id) {
            return false;
        }
        if ($method === 'approveVersion' || ($method === 'approveCheck' && $check->document_version_id !== null)
            || ($method === 'submitCheck' && $this->input('document_version_id') !== null)) {
            return Gate::allows('downloadDocumentFile', $subject);
        }

        return true;
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys($this->all()) as $key) {
                if (! array_key_exists($key, $this->rules())) {
                    $validator->errors()->add($key, 'Field ini tidak boleh dikirim.');
                }
            }
            if ($this->query() !== []) {
                $validator->errors()->add('query', 'Parameter pengajuan harus dikirim pada request body.');
            }
        }];
    }
}
