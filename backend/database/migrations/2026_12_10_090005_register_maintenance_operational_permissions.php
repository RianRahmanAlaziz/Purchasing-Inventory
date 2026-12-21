<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.vehicles.view',
            'maintenance.vehicles.view-all-companies',
            'maintenance.vehicles.manage',
            'maintenance.vehicles.manage-all-companies',
            'maintenance.meters.view',
            'maintenance.meters.record',
            'maintenance.meters.correct',
            'maintenance.operational.view',
            'maintenance.operational.manage-enrollment',
            'maintenance.operational.manage-pic',
            'maintenance.calendars.view',
            'maintenance.calendars.manage',
            'maintenance.exemptions.view',
            'maintenance.exemptions.request',
            'maintenance.exemptions.decide',
            'maintenance.reminders.view',
            'maintenance.reminders.record',
        ]);
    }

    public function down(): void
    {
        // Keep permission definitions and administrator-managed grants for forward recovery.
    }
};
