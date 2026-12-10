<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.plans.view',
            'maintenance.plans.manage',
        ]);
    }

    public function down(): void
    {
        // Preserve definitions and administrator-managed grants.
    }
};
