<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.asset-disposals.view',
            'maintenance.asset-disposals.create',
            'maintenance.asset-disposals.approve',
            'maintenance.asset-disposals.reject',
            'maintenance.asset-disposals.cancel',
            'maintenance.asset-disposals.complete',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};

