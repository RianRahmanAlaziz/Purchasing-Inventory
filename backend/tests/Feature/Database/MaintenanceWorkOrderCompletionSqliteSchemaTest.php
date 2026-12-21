<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenanceWorkOrderCompletionSqliteSchemaTest extends TestCase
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

    public function test_completion_fields_and_lossless_rollback(): void
    {
        $wo = $this->workOrder($this->fixture());
        $assignment = $this->event($wo);
        $before = $assignment->fresh()->getAttributes();
        $migration = require database_path('migrations/2026_12_14_090016_add_maintenance_work_order_completion_details.php');
        $migration->down();
        $migration->up();
        $this->assertSame($before, $assignment->fresh()->getAttributes());

        $row = $this->eventAttributes($wo, [
            'sequence_no' => 2, 'event_type' => 'complete', 'from_status' => 'in_progress', 'to_status' => 'completed',
            'assignee_id' => null, 'planned_at' => null, 'execution_mode' => null,
            'actual_work' => 'Synthetic work', 'work_result' => 'Synthetic result',
        ]);
        foreach ([['actual_work' => null], ['work_result' => '  '], [
            'event_type' => 'start', 'from_status' => 'assigned', 'to_status' => 'in_progress',
        ]] as $changes) {
            try {
                DB::table('maintenance_work_order_events')->insert(array_replace($row, $changes));
                $this->fail('Expected completion constraint violation.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('maint_woe_completion_chk', $exception->getMessage());
            }
        }
        $id = DB::table('maintenance_work_order_events')->insertGetId($row);
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_work_order_events', ['id' => $id, 'work_result' => 'Synthetic result']);
    }
}
