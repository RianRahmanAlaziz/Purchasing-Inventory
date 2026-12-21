<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.facility-checks.view',
            'maintenance.facility-checks.view-assigned',
            'maintenance.facility-checks.schedule',
            'maintenance.facility-checks.inspect',
            'maintenance.facility-checks.cancel',
            'maintenance.facility-checks.followup',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};
