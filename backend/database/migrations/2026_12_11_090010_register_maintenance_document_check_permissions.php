<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.documents.checks.submit',
            'maintenance.documents.checks.decide',
        ]);
    }

    public function down(): void
    {
        // Preserve administrator-managed grants.
    }
};
