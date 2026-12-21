<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.work-orders.parts.return',
            'maintenance.work-orders.parts.return-all-companies',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};
