<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class AssetTransactionCoordinatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    public function test_seeded_row_can_be_acquired_inside_transaction(): void
    {
        DB::transaction(function (): void {
            app(AssetTransactionCoordinator::class)->acquire();
            app(AssetTransactionCoordinator::class)->acquire();
            $this->assertSame(1, DB::table('asset_transaction_coordination')->count());
        });
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_requires_active_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(AssetTransactionCoordinator::class)->acquire();
    }

    public function test_missing_row_fails_closed_and_rollback_restores_it(): void
    {
        try {
            DB::transaction(function (): void {
                DB::table('asset_transaction_coordination')->where('id', 1)->delete();
                app(AssetTransactionCoordinator::class)->acquire();
                $this->fail('Missing coordination row must fail.');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('Baris koordinasi aset tidak tersedia.', $e->getMessage());
        }
        $this->assertTrue(DB::table('asset_transaction_coordination')->where('id', 1)->exists());
    }

    public function test_nested_transaction_rollback_preserves_outer_coordination_row(): void
    {
        DB::transaction(function (): void {
            app(AssetTransactionCoordinator::class)->acquire();

            try {
                DB::transaction(function (): void {
                    app(AssetTransactionCoordinator::class)->acquire();
                    DB::table('asset_transaction_coordination')->where('id', 1)->delete();
                    throw new RuntimeException('Rollback nested transaction.');
                });
            } catch (RuntimeException $e) {
                $this->assertSame('Rollback nested transaction.', $e->getMessage());
            }

            $this->assertSame(1, DB::transactionLevel());
            $this->assertTrue(DB::table('asset_transaction_coordination')->where('id', 1)->exists());
            app(AssetTransactionCoordinator::class)->acquire();
        });

        $this->assertSame(0, DB::transactionLevel());
    }
}
