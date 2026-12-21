<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenanceWorkOrderSchemaTest extends TestCase
{
    use DatabaseTransactions, MaintenanceWorkOrderSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function rejects(array $codes, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $codes);
        }
    }

    public function test_draft_relations_snapshot_and_original_request_are_preserved(): void
    {
        $f = $this->fixture();
        $before = $f[0]->getAttributes();
        $wo = $this->workOrder($f);
        $this->assertSame('draft', $wo->status);
        $this->assertSame($f[0]->id, $wo->request->id);
        $this->assertSame($f[1]->id, $wo->asset->id);
        $this->assertSame($f[2]->id, $wo->company->id);
        $this->assertSame($f[3]->id, $wo->creator->id);
        $this->assertSame($wo->id, $f[0]->workOrders()->sole()->id);
        $this->assertSame($wo->id, $f[1]->workOrders()->sole()->id);
        $this->assertSame($before, $f[0]->fresh()->getAttributes());
        $this->assertSame(0, $f[0]->transitions()->count());
        $this->assertSame(0, $wo->events()->count());
    }

    public function test_one_non_cancelled_wo_per_request_including_closed(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        $this->rejects([1062], fn () => $this->workOrder($f));
        // Raw SQL is solely a fixture to prove the constraint, not a workflow.
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        $this->rejects([1062], fn () => $this->workOrder($f));
        $this->assertSame(1, $f[0]->workOrders()->count());
    }

    public function test_cancelled_replacement_retains_multiple_historical_rows(): void
    {
        $f = $this->fixture();
        $first = $this->workOrder($f);
        DB::table('maintenance_work_orders')->where('id', $first->id)->update(['status' => 'cancelled']);
        $second = $this->workOrder($f);
        DB::table('maintenance_work_orders')->where('id', $second->id)->update(['status' => 'cancelled']);
        $third = $this->workOrder($f);
        $this->assertSame(3, $f[0]->workOrders()->count());
        $this->assertNull($first->fresh()->non_cancelled_request_id);
        $this->assertSame((int) $f[0]->id, (int) $third->non_cancelled_request_id);
        $this->rejects([1062], fn () => $this->workOrder($f));
    }

    public function test_standalone_schema_accepts_multiple_orders_without_request(): void
    {
        $f = $this->fixture();
        $a = $this->workOrder($f, ['request_id' => null, 'work_type' => 'preventive']);
        $b = $this->workOrder($f, ['request_id' => null, 'work_type' => 'inspection']);
        $this->assertNotSame($a->id, $b->id);
        $this->assertNull($a->non_cancelled_request_id);
        $this->assertNull($b->request);
        $this->assertSame(0, $f[0]->workOrders()->count());
    }

    public function test_header_checks_and_unique_identity_are_enforced(): void
    {
        $f = $this->fixture();
        foreach ([
            ['status' => 'invalid'], ['status' => 'DRAFT'], ['work_type' => 'unknown'],
            ['scope_description' => '   '], ['fingerprint' => 'short'],
        ] as $changes) {
            $this->rejects([3819, 4025], fn () => DB::table('maintenance_work_orders')->insert($this->workOrderAttributes($f, $changes)));
        }
        $wo = $this->workOrder($f);
        $this->rejects([1062], fn () => $this->workOrder($f, ['request_id' => null, 'work_order_no' => $wo->work_order_no]));
        $this->rejects([1062], fn () => $this->workOrder($f, ['request_id' => null, 'idempotency_key' => $wo->idempotency_key]));
    }

    public function test_foreign_keys_restrict_orphan_header_and_history_deletion(): void
    {
        $f = $this->fixture();
        $this->rejects([1452], fn () => $this->workOrder($f, ['asset_id' => 999999999]));
        $wo = $this->workOrder($f);
        $event = $this->event($wo);
        $this->rejects([1451], fn () => DB::table('maintenance_requests')->where('id', $f[0]->id)->delete());
        $this->rejects([1451], fn () => DB::table('maintenance_work_orders')->where('id', $wo->id)->delete());
        $this->assertDatabaseHas('maintenance_work_order_events', ['id' => $event->id]);
    }

    public function test_header_model_is_guarded_immutable_in_foundation_and_requires_draft(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        foreach (['idempotency_key', 'fingerprint', 'non_cancelled_request_id', 'scope_description'] as $field) {
            $this->assertArrayNotHasKey($field, $wo->toArray());
        }
        $this->assertSame(['*'], $wo->getGuarded());
        foreach ([
            fn () => $this->workOrder($f, ['request_id' => null, 'status' => 'assigned']),
            fn () => $wo->forceFill(['status' => 'assigned'])->save(),
            fn () => $wo->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected foundation model guard.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('Work Order', $exception->getMessage());
            }
        }
        $this->assertSame('draft', $wo->fresh()->status);
    }

    public function test_assignment_event_records_internal_pic_and_vendor_mode(): void
    {
        $wo = $this->workOrder($this->fixture());
        $first = $this->event($wo);
        $second = $this->event($wo, [
            'sequence_no' => 2, 'event_type' => 'reassign', 'from_status' => 'assigned', 'execution_mode' => 'vendor',
        ]);
        $this->assertSame($wo->id, $first->workOrder->id);
        $this->assertSame($first->actor_id, $first->actor->id);
        $this->assertSame($second->assignee_id, $second->assignee->id);
        $this->assertNotNull($second->planned_at);
        $this->assertSame('vendor', $second->execution_mode);
        $this->assertSame([1, 2], $wo->events()->pluck('sequence_no')->all());
        // No Action or status projection in this increment.
        $this->assertSame('draft', $wo->fresh()->status);
    }

    public function test_event_checks_reject_wrong_path_missing_pic_and_duplicate_identity(): void
    {
        $wo = $this->workOrder($this->fixture());
        foreach ([
            ['sequence_no' => 0], ['event_type' => 'close'], ['from_status' => 'DRAFT'],
            ['assignee_id' => null], ['planned_at' => null], ['execution_mode' => null],
            ['execution_mode' => 'unknown'], ['reason' => '  '],
        ] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->event($wo, $changes));
        }
        $first = $this->event($wo);
        $this->rejects([1062], fn () => $this->event($wo));
        $this->rejects([1062], fn () => $this->event($wo, ['sequence_no' => 2, 'idempotency_key' => $first->idempotency_key]));
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_event_and_migration_rollback_protect_existing_history(): void
    {
        $wo = $this->workOrder($this->fixture());
        $event = $this->event($wo);
        foreach (['reason', 'idempotency_key', 'fingerprint'] as $field) {
            $this->assertArrayNotHasKey($field, $event->toArray());
        }
        foreach ([fn () => $event->forceFill(['reason' => 'Changed'])->save(), fn () => $event->delete()] as $operation) {
            try {
                $operation();
                $this->fail('Expected immutable event guard.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('Histori event', $exception->getMessage());
            }
        }
        foreach (['2026_12_14_090011_create_maintenance_work_order_events_table.php', '2026_12_14_090010_create_maintenance_work_orders_table.php'] as $file) {
            $migration = require database_path('migrations/'.$file);
            try {
                $migration->down();
                $this->fail('Expected rollback guard.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('maintenance_work_order_events', ['id' => $event->id, 'reason' => 'Synthetic assignment']);
    }
}
