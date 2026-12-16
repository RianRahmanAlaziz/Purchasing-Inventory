<?php
declare(strict_types=1);
use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;
return new class extends Migration {
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.company-scopes.manage',
            'maintenance.vehicle-loans.create',
            'maintenance.vehicle-loans.view-own',
            'maintenance.vehicle-loans.cancel-own',
            'maintenance.vehicle-loans.view',
            'maintenance.vehicle-loans.approve',
            'maintenance.vehicle-loans.reject',
            'maintenance.vehicle-loans.cancel',
            'maintenance.vehicle-loans.handover',
            'maintenance.vehicle-loans.return',
        ]);
    }
    public function down(): void { /* Preserve administrator-managed grants. */ }
};
