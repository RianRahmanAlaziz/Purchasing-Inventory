<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Inventory\Exceptions\StockConflictException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LogicException;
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
}
