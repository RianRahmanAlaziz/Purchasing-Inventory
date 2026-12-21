<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.ga-dashboard.view',
            'maintenance.ga-reports.view',
            'maintenance.ga-reports.export',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};
