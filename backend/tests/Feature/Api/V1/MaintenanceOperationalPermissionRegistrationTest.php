<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceOperationalPermissionRegistrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_migration_registers_web_permissions_idempotently_without_changing_grants(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $tables = ['roles', 'role_has_permissions', 'model_has_permissions', 'model_has_roles'];
        $snapshot = static fn (): array => array_map(
            static fn (string $table): array => DB::table($table)->get()->map(static fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all(),
            $tables
        );
        $before = $snapshot();
        $migration = require database_path('migrations/2026_12_10_090005_register_maintenance_operational_permissions.php');
        try {
            $migration->up();
            $migration->up();
            foreach ([
                'maintenance.vehicles.view',
                'maintenance.vehicles.view-all-companies',
                'maintenance.vehicles.manage',
                'maintenance.vehicles.manage-all-companies',
                'maintenance.meters.view',
                'maintenance.meters.record',
                'maintenance.meters.correct',
                'maintenance.operational.view',
                'maintenance.operational.manage-enrollment',
                'maintenance.operational.manage-pic',
                'maintenance.calendars.view',
                'maintenance.calendars.manage',
                'maintenance.exemptions.view',
                'maintenance.exemptions.request',
                'maintenance.exemptions.decide',
                'maintenance.reminders.view',
                'maintenance.reminders.record',
            ] as $name) {
                $this->assertSame(1, Permission::query()->where('name', $name)->where('guard_name', 'web')->count(), $name);
            }
            $this->assertSame($before, $snapshot());
            $migration->down();
            $this->assertSame($before, $snapshot());
            $this->assertDatabaseHas('permissions', ['name' => 'maintenance.reminders.record', 'guard_name' => 'web']);
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}
