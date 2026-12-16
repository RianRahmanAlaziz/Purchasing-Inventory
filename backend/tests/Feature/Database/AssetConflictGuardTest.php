<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Inventory\Exceptions\StockConflictException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use Illuminate\Support\Str;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class AssetConflictGuardTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(AssetTransactionCoordinator::class)->acquire();
    }

    public function test_legacy_asset_without_activity_or_with_requested_loan_is_allowed(): void
    {
        $f = $this->fixture();
        $guard = app(AssetConflictGuard::class);
        $guard->assertNoOpenActivity($f[0]->id);
        $guard->assertLoanInventoryAllowed($f[0]->id);
        $guard->assertWorkOrderInventoryAllowed($f[0]->id);
        $loan = $this->loan($f);
        $guard->assertNoOpenActivity($f[0]->id);
        $this->assertSame('requested', $loan->fresh()->status);
        $this->assertSame(0, $loan->events()->count());
    }

    public function test_approved_loan_blocks_outbound_activity(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3]);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'approved']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    public function test_cancelled_approval_no_longer_blocks_activity(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3]);
        $this->event($loan, $f[3], ['sequence_no' => 2, 'event_type' => 'cancel',
            'from_status' => 'approved', 'to_status' => 'cancelled']);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'cancelled']);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
        $this->assertSame(2, $loan->events()->count());
    }

    public function test_inconsistent_loan_header_fails_closed(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => 'cancelled']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }
    private function draftWorkOrder(array $f): MaintenanceWorkOrder
    {
        $row = new MaintenanceWorkOrder();
        $row->forceFill([
            'work_order_no' => 'WO-'.Str::ulid(),
            'request_id' => null,
            'asset_id' => $f[0]->id,
            'company_id' => $f[1]->id,
            'work_type' => 'inspection',
            'status' => 'draft',
            'scope_description' => 'Synthetic inspection',
            'created_by' => $f[3]->id,
            'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid()),
        ])->save();
        return $row;
    }

    public function test_draft_work_order_blocks_outbound_activity(): void
    {
        $f = $this->fixture();
        $this->draftWorkOrder($f);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }

    public function test_inconsistent_closed_work_order_fails_closed(): void
    {
        $f = $this->fixture();
        $wo = $this->draftWorkOrder($f);
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        $this->expectException(StockConflictException::class);
        app(AssetConflictGuard::class)->assertNoOpenActivity($f[0]->id);
    }
}
