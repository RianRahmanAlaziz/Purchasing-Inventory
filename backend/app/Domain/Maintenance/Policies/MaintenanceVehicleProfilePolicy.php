<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;

final class MaintenanceVehicleProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('maintenance.vehicles.view')
            && $user->can(
                'maintenance.vehicles.view-all-companies'
            );
    }

    public function view(
        User $user,
        MaintenanceVehicleProfile $profile
    ): bool {
        return $this->viewAny($user) && app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $profile->asset->company_id);
    }

    public function create(User $user): bool
    {
        return $user->can('maintenance.vehicles.manage')
            && $user->can(
                'maintenance.vehicles.manage-all-companies'
            );
    }

    public function update(
        User $user,
        MaintenanceVehicleProfile $profile
    ): bool {
        return $this->create($user) && app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $profile->asset->company_id);
    }

    public function viewMeterCoverage(User $user): bool
    {
        return $user->is_active && $this->viewAny($user)
            && $user->can('maintenance.meters.view');
    }

    public function viewCompliance(User $user): bool
    {
        return $this->viewMeterCoverage($user)
            && $user->can('maintenance.operational.view');
    }

    public function viewReminders(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewCompliance($user) && $this->view($user, $profile)
            && $user->can('maintenance.reminders.view');
    }

    public function recordReminder(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewCompliance($user) && $this->update($user, $profile)
            && $user->can('maintenance.reminders.record');
    }

    public function viewMeters(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewMeterCoverage($user) && $this->view($user, $profile);
    }

    public function recordMeter(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $user->is_active && $this->update($user, $profile)
            && $user->can('maintenance.meters.record');
    }

    public function correctMeter(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $user->is_active && $this->update($user, $profile)
            && $user->can('maintenance.meters.correct');
    }

    public function viewOperational(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $user->is_active && $this->view($user, $profile)
            && $user->can('maintenance.operational.view');
    }

    public function manageEnrollment(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $user->is_active && $this->update($user, $profile)
            && $user->can('maintenance.operational.manage-enrollment');
    }

    public function managePic(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $user->is_active && $this->update($user, $profile)
            && $user->can('maintenance.operational.manage-pic');
    }

    public function viewServiceHistory(User $user): bool
    {
        return $this->viewMeterCoverage($user) && $user->can('maintenance.services.view');
    }

    public function submitServiceEvidence(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewMeters($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.services.submit');
    }

    public function decideServiceEvidence(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewMeters($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.services.decide');
    }

    public function viewServiceSchedules(User $user): bool
    {
        return $this->viewMeterCoverage($user) && $user->can('maintenance.plans.view');
    }

    public function viewMaintenancePlans(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewServiceSchedules($user) && $this->view($user, $profile);
    }

    public function manageMaintenancePlans(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewMaintenancePlans($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.plans.manage');
    }

    public function viewDocumentMonitoring(User $user): bool
    {
        return $user->is_active && $this->viewAny($user)
            && ($user->roles()->where('guard_name', 'web')->exists()
                || $user->employee()->where('is_active', true)->exists())
            && $user->can('maintenance.documents.view');
    }

    public function viewDocuments(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocumentMonitoring($user) && $this->view($user, $profile);
    }

    public function proposeDocumentRule(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.rules.propose');
    }

    public function decideDocumentRule(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.rules.decide');
    }

    public function submitDocumentEvidence(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.evidence.submit');
    }

    public function decideDocumentEvidence(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.evidence.decide');
    }

    public function submitDocumentCheck(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.checks.submit');
    }

    public function decideDocumentCheck(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.checks.decide');
    }

    public function uploadDocumentFile(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile) && $this->update($user, $profile)
            && $user->can('maintenance.documents.files.upload');
    }

    public function downloadDocumentFile(User $user, MaintenanceVehicleProfile $profile): bool
    {
        return $this->viewDocuments($user, $profile)
            && $user->can('maintenance.documents.files.download');
    }

    public function viewPreventiveReminderConfig(User $user): bool
    {
        return $this->eligibleReminderAccount($user) && $this->viewAny($user)
            && $user->can('maintenance.preventive-reminders.config.view');
    }

    public function managePreventiveReminderConfig(User $user): bool
    {
        return $this->viewPreventiveReminderConfig($user) && $this->create($user)
            && $user->can('maintenance.preventive-reminders.config.manage');
    }

    public function receivePreventiveReminders(User $user): bool
    {
        // Temporary conservative scope until D-11 is implemented. Explicit
        // GA/PIC assignment never grants access to another company's data.
        return $this->eligibleReminderAccount($user)
            && $this->viewServiceSchedules($user) && $this->viewDocumentMonitoring($user)
            && $user->can('maintenance.preventive-reminders.receive');
    }

    public function viewPreventiveReminderHistory(User $user): bool
    {
        return $this->eligibleReminderAccount($user)
            && $this->viewServiceSchedules($user) && $this->viewDocumentMonitoring($user)
            && $user->can('maintenance.preventive-reminders.history.view');
    }

    private function eligibleReminderAccount(User $user): bool
    {
        return $user->is_active && ($user->roles()->where('guard_name', 'web')->exists()
            || $user->employee()->where('is_active', true)->exists());
    }

    public function delete(
        User $user,
        MaintenanceVehicleProfile $profile
    ): bool {
        return false;
    }
}
