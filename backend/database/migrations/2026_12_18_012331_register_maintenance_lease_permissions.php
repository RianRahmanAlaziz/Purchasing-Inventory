<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.leases.view',
            'maintenance.leases.create',
            'maintenance.leases.monitor',
            'maintenance.leases.files.upload',
            'maintenance.leases.files.download',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};
