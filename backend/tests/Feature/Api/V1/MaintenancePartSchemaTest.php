<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Support\MaintenancePartSchemaFixtures;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenancePartSchemaTest extends TestCase
{
    use DatabaseTransactions, MaintenanceWorkOrderSchemaFixtures, MaintenancePartSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function rejects(array $codes, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $e) {
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), $codes);
        }
    }

    public function test_planning_and_schema_relations_do_not_mutate_inventory(): void
    {
        $wo = $this->workOrder($this->fixture());
        $item = $this->sku();
        $before = $item->fresh()->getAttributes();
        $balances = DB::table('inventory_balances')->where('item_id', $item->id)->get()->all();
        $part = $this->part($wo, $item);
        $issue = $this->transactionRecord($part);
        $ret = $this->transactionRecord($part, ['transaction_type' => 'return', 'original_issue_id' => $issue->id, 'quantity' => '0.125']);
        $this->assertSame('5.250', $part->qty_requested);
        $this->assertSame('1.125', $issue->quantity);
        $this->assertSame($wo->id, $part->workOrder->id);
        $this->assertSame($item->id, $part->item->id);
        $this->assertSame($wo->created_by, $part->authorizer->id);
        $this->assertSame($part->id, $wo->parts()->sole()->id);
        $this->assertSame($issue->id, $ret->originalIssue->id);
        $this->assertSame($ret->id, $issue->returns()->sole()->id);
        $this->assertSame(2, $part->transactions()->count());
        $this->assertNull($issue->movement);
        $this->assertSame($before, $item->fresh()->getAttributes());
        $this->assertEquals($balances, DB::table('inventory_balances')->where('item_id', $item->id)->get()->all());
        $this->assertSame(0, DB::table('stock_movements')->where('item_id', $item->id)->count());
    }

    public function test_part_constraints_and_unique_key(): void
    {
        $wo = $this->workOrder($this->fixture());
        $item = $this->sku();
        foreach ([['qty_requested' => 0], ['qty_requested' => '-0.001'], ['unit_snapshot' => ' '], ['reason' => ' '], ['fingerprint' => 'short']] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->part($wo, $item, $changes));
        }
        $part = $this->part($wo, $item);
        $this->rejects([1062], fn () => $this->part($wo, $item));
        $this->rejects([1062], fn () => $this->part($wo, $this->sku(), ['idempotency_key' => $part->idempotency_key]));
        $this->rejects([1452], fn () => $this->part($wo, $this->sku(), ['item_id' => 999999999]));
    }

    public function test_return_reference_is_required_and_cannot_cross_part_lines(): void
    {
        $wo = $this->workOrder($this->fixture());
        $part = $this->part($wo, $this->sku());
        $other = $this->part($wo, $this->sku());
        $issue = $this->transactionRecord($part);
        foreach ([['quantity' => 0], ['quantity' => '-1.000'], ['transaction_type' => 'invalid'],
            ['transaction_type' => 'return'], ['original_issue_id' => $issue->id], ['reason' => ' ']] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->transactionRecord($part, $changes));
        }
        $this->rejects([1452], fn () => $this->transactionRecord($other, ['transaction_type' => 'return', 'original_issue_id' => $issue->id]));
        $this->rejects([1452], fn () => $this->transactionRecord($part, ['transaction_type' => 'return', 'original_issue_id' => 999999999]));
        $this->rejects([1062], fn () => $this->transactionRecord($part, ['idempotency_key' => $issue->idempotency_key]));
        $this->transactionRecord($part, ['transaction_type' => 'return', 'original_issue_id' => $issue->id]);
        $this->assertSame(2, $part->transactions()->count());
    }

    public function test_each_transaction_can_link_only_one_stock_movement_and_restrict_deletion(): void
    {
        $wo = $this->workOrder($this->fixture());
        $item = $this->sku();
        $part = $this->part($wo, $item);
        $issue = $this->transactionRecord($part);
        $ret = $this->transactionRecord($part, ['transaction_type' => 'return', 'original_issue_id' => $issue->id, 'quantity' => '0.125']);
        $id = DB::table('stock_movements')->insertGetId($this->movementRow($part, $issue));
        $returnId = DB::table('stock_movements')->insertGetId($this->movementRow($part, $ret, [
            'movement_type' => 'maintenance_return', 'quantity_change' => '0.125', 'balance_before' => '3.875', 'balance_after' => '4.000',
        ]));
        $this->assertSame($id, $issue->movement->id);
        $this->assertSame($returnId, $ret->movement->id);
        $this->assertSame($issue->id, StockMovement::query()->findOrFail($id)->maintenancePartIssue->id);
        $this->rejects([1062], fn () => DB::table('stock_movements')->insert($this->movementRow($part, $issue)));
        $this->rejects([1452], fn () => DB::table('stock_movements')->insert($this->movementRow($part, null, ['maintenance_part_issue_id' => 999999999])));
        $this->rejects([1451], fn () => DB::table('maintenance_part_issues')->where('id', $issue->id)->delete());
        $this->rejects([1451], fn () => DB::table('maintenance_work_order_parts')->where('id', $part->id)->delete());
        $this->rejects([1451], fn () => DB::table('maintenance_work_orders')->where('id', $wo->id)->delete());
        $this->assertSame(2, DB::table('stock_movements')->where('item_id', $item->id)->count());
    }

    public function test_existing_stock_adjustment_remains_unchanged_with_nullable_source(): void
    {
        $f = $this->fixture();
        $item = $this->sku();
        $stock = app(StockService::class);
        $a = $stock->adjustTo($item->id, '0.000', '5.125', 'Synthetic physical stock', $f[3]->id, (string) Str::uuid(), $f[2]->id);
        $b = $stock->adjustTo($item->id, '5.125', '4.000', 'Synthetic recount', $f[3]->id, (string) Str::uuid(), $f[2]->id);
        $this->assertSame('4.000', $item->fresh()->stock_quantity);
        foreach ([$a, $b] as $adjustment) {
            $this->assertNull($adjustment->movement->maintenance_part_issue_id);
            $this->assertSame('adjustment', $adjustment->movement->movement_type);
        }
        $this->assertSame(2, DB::table('stock_movements')->where('item_id', $item->id)->count());
    }

    public function test_models_and_rollback_protect_audit(): void
    {
        $part = $this->part($this->workOrder($this->fixture()), $this->sku());
        $issue = $this->transactionRecord($part);
        foreach ([$part, $issue] as $row) {
            $this->assertSame(['*'], $row->getGuarded());
            $this->assertArrayNotHasKey('idempotency_key', $row->toArray());
            $this->assertArrayNotHasKey('fingerprint', $row->toArray());
            foreach ([fn () => $row->forceFill(['reason' => 'Changed'])->save(), fn () => $row->delete()] as $operation) {
                try {
                    $operation();
                    $this->fail('Expected immutable model.');
                } catch (LogicException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            }
        }
        foreach (['2026_12_15_090028_link_maintenance_part_issues_to_stock_movements.php', '2026_12_15_090027_create_maintenance_part_issues_table.php', '2026_12_15_090026_create_maintenance_work_order_parts_table.php'] as $file) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail('Expected rollback guard.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
            }
        }
        $this->assertDatabaseHas('maintenance_part_issues', ['id' => $issue->id]);
    }
}
