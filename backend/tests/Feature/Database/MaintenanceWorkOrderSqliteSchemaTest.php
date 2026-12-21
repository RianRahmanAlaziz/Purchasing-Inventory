<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenanceWorkOrderSqliteSchemaTest extends TestCase
{
    use MaintenanceWorkOrderSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    private function rejects(string $message, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected SQLite constraint violation.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_generated_key_releases_only_cancelled_request_and_allows_standalone(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        $this->rejects('UNIQUE constraint failed', fn () => $this->workOrder($f));
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'cancelled']);
        $replacement = $this->workOrder($f);
        DB::table('maintenance_work_orders')->where('id', $replacement->id)->update(['status' => 'closed']);
        $this->rejects('UNIQUE constraint failed', fn () => $this->workOrder($f));
        $this->workOrder($f, ['request_id' => null]);
        $this->workOrder($f, ['request_id' => null]);
        $this->assertSame(2, $f[0]->workOrders()->count());
        $this->assertNull($wo->fresh()->non_cancelled_request_id);
    }

    public function test_sqlite_header_and_event_checks_and_restrictive_foreign_keys(): void
    {
        $f = $this->fixture();
        $this->rejects('maint_wo_status_chk', fn () => DB::table('maintenance_work_orders')->insert($this->workOrderAttributes($f, ['status' => 'DRAFT'])));
        $wo = $this->workOrder($f);
        $this->rejects('maint_woe_assignment_chk', fn () => $this->event($wo, ['assignee_id' => null]));
        $this->rejects('maint_woe_path_chk', fn () => $this->event($wo, ['to_status' => 'closed']));
        $this->event($wo);
        $this->rejects('UNIQUE constraint failed', fn () => $this->event($wo));
        $this->rejects('FOREIGN KEY constraint failed', fn () => DB::table('maintenance_work_orders')->where('id', $wo->id)->delete());
        $this->assertSame(1, $wo->events()->count());
    }
}
