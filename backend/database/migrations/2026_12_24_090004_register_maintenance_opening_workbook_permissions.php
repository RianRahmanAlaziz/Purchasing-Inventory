<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.assets.import-existing',
            'maintenance.assets.export',
        ]);
    }

    public function down(): void
    {
        // Preserve permission definitions and existing grants.
    }
};
