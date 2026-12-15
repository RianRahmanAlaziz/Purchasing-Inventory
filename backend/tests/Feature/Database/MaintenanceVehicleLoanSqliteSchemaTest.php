<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceVehicleLoanSqliteSchemaTest extends TestCase
{
    use MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:']);
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    private function rejects(string $message, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected SQLite constraint violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_generated_custody_key_and_booking_window(): void
    {
        $f = $this->fixture();
        $this->rejects('maint_vl_window_chk', fn () => DB::table('maintenance_vehicle_loans')->insert($this->loanAttributes($f, ['planned_end_at' => now()->subDay()])));
        $a = $this->loan($f);
        $b = $this->loan($f);
        DB::table('maintenance_vehicle_loans')->where('id', $a->id)->update(['status' => 'handed_over']);
        $this->rejects('UNIQUE constraint failed', fn () => DB::table('maintenance_vehicle_loans')->where('id', $b->id)->update(['status' => 'handed_over']));
        DB::table('maintenance_vehicle_loans')->where('id', $a->id)->update(['status' => 'returned']);
        DB::table('maintenance_vehicle_loans')->where('id', $b->id)->update(['status' => 'handed_over']);
        $this->assertNull($a->fresh()->outstanding_asset_id);
        $this->assertSame((int) $f[0]->id, (int) $b->fresh()->outstanding_asset_id);
    }

    public function test_event_checks_and_restrictive_foreign_keys(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->rejects('maint_vle_path_chk', fn () => $this->event($loan, $f[3], ['sequence_no' => 3]));
        $this->rejects('maint_vle_physical_chk', fn () => $this->event($loan, $f[3], array_replace($this->handoverFields(), ['odometer_km' => null])));
        $this->event($loan, $f[3]);
        $this->rejects('UNIQUE constraint failed', fn () => $this->event($loan, $f[3]));
        $this->rejects('FOREIGN KEY constraint failed', fn () => DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->delete());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
