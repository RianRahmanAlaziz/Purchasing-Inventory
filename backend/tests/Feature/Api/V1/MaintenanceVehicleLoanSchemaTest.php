<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceVehicleLoanSchemaTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function rejects(array $codes, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $e) {
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), $codes);
        }
    }

    public function test_original_booking_reuses_asset_and_actor_without_mutating_meter_or_stock(): void
    {
        $f = $this->fixture();
        $before = [$f[0]->getAttributes(), $f[4]->getAttributes(), DB::table('stock_movements')->count(),
            DB::table('maintenance_meter_readings')->count()];
        $loan = $this->loan($f);
        $this->assertSame('requested', $loan->status);
        $this->assertSame($f[0]->id, $loan->asset->id);
        $this->assertSame($f[1]->id, $loan->company->id);
        $this->assertSame($f[2]->id, $loan->borrower->id);
        $this->assertSame($loan->id, $f[0]->vehicleLoans()->sole()->id);
        $this->assertTrue($loan->planned_end_at->greaterThan($loan->planned_start_at));
        $this->assertNull($loan->outstanding_asset_id);
        $this->assertSame(0, $loan->events()->count());
        $this->assertSame($before, [$f[0]->fresh()->getAttributes(), $f[4]->fresh()->getAttributes(),
            DB::table('stock_movements')->count(), DB::table('maintenance_meter_readings')->count()]);
    }

    public function test_header_constraints_and_unique_identity(): void
    {
        $f = $this->fixture();
        foreach ([['status' => 'REQUESTED'], ['status' => 'unknown'], ['purpose' => ' '],
            ['planned_end_at' => now()->subDay()], ['planned_start_at' => now()->subDay()],
            ['fingerprint' => 'short']] as $changes) {
            $this->rejects([3819, 4025], fn () => DB::table('maintenance_vehicle_loans')->insert($this->loanAttributes($f, $changes)));
        }
        $loan = $this->loan($f);
        $this->rejects([1062], fn () => $this->loan($f, ['loan_no' => $loan->loan_no]));
        $this->rejects([1062], fn () => $this->loan($f, ['idempotency_key' => $loan->idempotency_key]));
    }

    public function test_pending_requests_can_overlap_but_physical_custody_is_unique(): void
    {
        $f = $this->fixture();
        $a = $this->loan($f);
        $b = $this->loan($f, ['planned_start_at' => $a->planned_start_at, 'planned_end_at' => $a->planned_end_at]);
        $other = $this->loan($this->fixture());
        // Raw projection writes are synthetic constraint tests, not workflow.
        DB::table('maintenance_vehicle_loans')->where('id', $a->id)->update(['status' => 'handed_over']);
        $this->rejects([1062], fn () => DB::table('maintenance_vehicle_loans')->where('id', $b->id)->update(['status' => 'handed_over']));
        DB::table('maintenance_vehicle_loans')->where('id', $other->id)->update(['status' => 'handed_over']);
        $this->assertSame((int) $f[0]->id, (int) $a->fresh()->outstanding_asset_id);
        DB::table('maintenance_vehicle_loans')->where('id', $a->id)->update(['status' => 'returned']);
        DB::table('maintenance_vehicle_loans')->where('id', $b->id)->update(['status' => 'handed_over']);
        $this->assertNull($a->fresh()->outstanding_asset_id);
        $this->assertSame((int) $f[0]->id, (int) $b->fresh()->outstanding_asset_id);
    }

    public function test_event_paths_and_physical_fields_are_constrained(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        foreach ([['sequence_no' => 0], ['sequence_no' => 2], ['event_type' => 'APPROVE'], ['to_status' => 'returned'],
            ['reason' => ' '], ['odometer_km' => '0.000'], ['condition_note' => 'Not physical']] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->event($loan, $f[3], $changes));
        }
        foreach ([['odometer_km' => null], ['odometer_km' => '-0.001'], ['condition_note' => null], ['condition_note' => ' ']] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->event($loan, $f[3], array_replace($this->handoverFields(), $changes)));
        }
        $approve = $this->event($loan, $f[3]);
        $out = $this->event($loan, $f[3], $this->handoverFields());
        $in = $this->event($loan, $f[3], $this->returnFields());
        $this->assertSame('12345.125', $out->odometer_km);
        $this->assertSame('12355.250', $in->odometer_km);
        $this->assertSame($loan->id, $out->loan->id);
        $this->assertSame($f[3]->id, $approve->actor->id);
        $this->assertSame([1, 2, 3], $loan->events()->pluck('sequence_no')->all());
        $this->assertSame('requested', $loan->fresh()->status);
    }

    public function test_rejection_and_cancellation_paths_and_duplicate_events(): void
    {
        $f = $this->fixture();
        $a = $this->loan($f);
        $b = $this->loan($f);
        $c = $this->loan($f);
        $r = $this->event($a, $f[3], ['event_type' => 'reject', 'to_status' => 'rejected']);
        $this->event($b, $f[2], ['event_type' => 'cancel', 'to_status' => 'cancelled']);
        $this->event($c, $f[3]);
        $this->event($c, $f[3], ['sequence_no' => 2, 'event_type' => 'cancel', 'from_status' => 'approved', 'to_status' => 'cancelled']);
        $this->rejects([1062], fn () => $this->event($a, $f[3]));
        $d = $this->loan($f);
        $this->rejects([1062], fn () => $this->event($d, $f[3], ['idempotency_key' => $r->idempotency_key]));
        $this->assertSame(2, $c->events()->count());
    }

    public function test_foreign_keys_restrict_orphan_rows_and_history_deletion(): void
    {
        $f = $this->fixture();
        $this->rejects([1452], fn () => $this->loan($f, ['asset_id' => 999999999]));
        $this->rejects([1452], fn () => $this->loan($f, ['company_id' => 999999999]));
        $this->rejects([1452], fn () => $this->loan($f, ['borrower_id' => 999999999]));
        $loan = $this->loan($f);
        $this->rejects([1452], fn () => $this->event($loan, $f[3], ['actor_id' => 999999999]));
        $event = $this->event($loan, $f[3]);
        $this->rejects([1451], fn () => DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->delete());
        $this->assertDatabaseHas('maintenance_vehicle_loan_events', ['id' => $event->id]);
    }

    public function test_model_guards_and_rollback_preserve_history(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $event = $this->event($loan, $f[3]);
        foreach ([$loan, $event] as $row) {
            $this->assertSame(['*'], $row->getGuarded());
            $this->assertArrayNotHasKey('idempotency_key', $row->toArray());
            $this->assertArrayNotHasKey('fingerprint', $row->toArray());
        }
        foreach ([fn () => $this->loan($f, ['status' => 'approved']), fn () => $loan->forceFill(['status' => 'approved'])->save(),
            fn () => $loan->delete(), fn () => $event->forceFill(['reason' => 'Changed'])->save(), fn () => $event->delete()] as $operation) {
            try {
                $operation();
                $this->fail('Expected model guard.');
            } catch (LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        foreach (['2026_12_15_090039_create_maintenance_vehicle_loan_events_table.php', '2026_12_15_090038_create_maintenance_vehicle_loans_table.php'] as $file) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail('Expected rollback guard.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
            }
        }
        $this->assertSame('requested', $loan->fresh()->status);
        $this->assertDatabaseHas('maintenance_vehicle_loan_events', ['id' => $event->id]);
    }
}
