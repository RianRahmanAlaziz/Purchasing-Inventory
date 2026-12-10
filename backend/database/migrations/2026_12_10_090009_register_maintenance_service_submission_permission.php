<?php

declare(strict_types=1);

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ModulePermissionRegistrar::class)->register(['maintenance.services.submit']);
    }

    public function down(): void
    {
        // Keep existing administrator-managed grants.
    }
};
