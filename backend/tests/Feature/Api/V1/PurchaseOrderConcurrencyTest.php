<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Purchasing\Actions\PurchaseOrderWorkflow;
use App\Domain\Purchasing\Actions\SaveDraftPurchaseOrder;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PurchaseOrderConcurrencyTest extends TestCase
{
    private array $fixture = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());

        $this->assertSame(
            'mysql',
            DB::getDefaultConnection()
        );

        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );

        $this->assertSame(0, DB::transactionLevel());

        Notification::fake();

        $this->fixture = DB::transaction(function (): array {
            $role = Role::findOrCreate('hr', 'web');

            $createdRoleId = $role->wasRecentlyCreated
                ? $role->id
                : null;

            $createdPermissionIds = [];

            foreach (['po.view', 'po.approve.hr'] as $name) {
                $permission = Permission::findOrCreate($name, 'web');

                if ($permission->wasRecentlyCreated) {
                    $createdPermissionIds[] = $permission->id;
                }
            }

            app(PermissionRegistrar::class)
                ->forgetCachedPermissions();
            $suffix = strtoupper(substr(
                str_replace('-', '', (string) Str::uuid()),
                0,
                6
            ));

            $prefix = 'R'.$suffix;

            $this->assertFalse(
                DB::table('purchase_order_number_sequences')
                    ->where('scope_key', 'prefix:'.$prefix)
                    ->exists()
            );

            $company = Company::query()->create([
                'name' => 'PO Race '.$suffix,
                'po_prefix' => $prefix,
            ]);

            $supplier = Supplier::query()->create([
                'code' => 'R-'.$suffix,
                'name' => 'Race Supplier '.$suffix,
                'normalized_name' => strtolower(
                    'Race Supplier '.$suffix
                ),
                'is_active' => true,
            ]);

            $category = Category::query()->create([
                'code' => 'R-'.$suffix,
                'name' => 'Race Category '.$suffix,
                'is_active' => true,
            ]);

            $item = Item::query()->create([
                'category_id' => $category->id,
                'sku' => 'R-'.$suffix,
                'name' => 'Race Item '.$suffix,
                'unit' => 'pcs',
                'minimum_stock' => '0.000',
                'item_type' => 'consumable',
                'is_active' => true,
            ]);

            $maker = User::factory()->create([
                'is_active' => true,
            ]);

            $maker->givePermissionTo('po.view');

            $first = User::factory()->create([
                'is_active' => true,
            ]);

            $second = User::factory()->create([
                'is_active' => true,
            ]);

            foreach ([$first, $second] as $reviewer) {
                $reviewer->assignRole($role);

                $reviewer->givePermissionTo([
                    'po.view',
                    'po.approve.hr',
                ]);
            }

            $po = app(SaveDraftPurchaseOrder::class)->create([
                'company_id' => $company->id,
                'supplier_id' => $supplier->id,
                'requested_for_employee_name' => 'Race Employee',
                'requested_for_department_name' => 'Race Department',
                'order_date' => '2026-11-04',
                'items' => [
                    [
                        'item_id' => $item->id,
                        'quantity' => '1.000',
                        'unit_price' => '1000000.00',
                    ],
                ],
                'tax_rate_ids' => [],
            ], (int) $maker->id);

            // Fake notifikasi submit agar tidak mengirim
            // notifikasi ke akun pengujian lain.
            app(PurchaseOrderWorkflow::class)
                ->submit($po, $maker);

            return [
                'company' => $company,
                'supplier' => $supplier,
                'category' => $category,
                'item' => $item,
                'maker' => $maker,
                'first' => $first,
                'second' => $second,
                'po' => $po,
                'prefix' => $prefix,
                'created_role_id' => $createdRoleId,
                'created_permission_ids' => $createdPermissionIds,
            ];
        });

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();
    }

    private function approveTogether(array $actors): array
    {
        $connection = config('database.connections.mysql');

        $directory = sys_get_temp_dir()
            .DIRECTORY_SEPARATOR
            .'po-race-'.Str::uuid();

        if (! mkdir($directory, 0700)) {
            throw new \RuntimeException(
                'Gagal membuat worker barrier.'
            );
        }

        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => $connection['password'],
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
        ];

        $processes = [];

        try {
            foreach ($actors as $index => $actor) {
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/decide_purchase_order.php'),
                    (string) $this->fixture['po']->id,
                    (string) $actor->id,
                    $directory,
                    (string) $index,
                ], base_path(), $environment, timeout: 40);

                $processes[] = $process;
                $process->start();
            }

            // Tunggu semua worker siap sebelum mulai.
            $deadline = microtime(true) + 15;

            do {
                clearstatcache();

                $ready = count(
                    glob($directory.'/ready-*') ?: []
                ) === count($processes);

                if ($ready) {
                    break;
                }

                foreach ($processes as $process) {
                    $this->assertTrue(
                        $process->isRunning(),
                        $process->getErrorOutput()
                    );
                }

                if (microtime(true) > $deadline) {
                    $this->fail('Worker tidak siap tepat waktu.');
                }

                usleep(10000);
            } while (true);

            file_put_contents(
                $directory.'/go',
                'start'
            );

            return array_map(function (Process $process): array {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput()
                );

                return json_decode(
                    $process->getOutput(),
                    true,
                    flags: JSON_THROW_ON_ERROR
                );
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(3);
                }
            }

            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }
    }

    private function assertSingleApproval(): void
    {
        $po = $this->fixture['po']->fresh();

        $this->assertSame('approved', $po->status);

        $this->assertSame(1, $po->order()->count());

        $this->assertSame(
            1,
            $po->approvals()
                ->where('status', 'approved')
                ->count()
        );

        $this->assertSame(
            1,
            $po->events()
                ->where('action', 'approved_hr')
                ->count()
        );

        $this->assertSame(
            1,
            $po->events()
                ->where('action', 'fully_approved')
                ->count()
        );

        $this->assertSame(
            1,
            $this->fixture['maker']
                ->notifications()
                ->count()
        );

        $this->assertSame(
            0,
            DB::table('stock_movements')
                ->where('item_id', $this->fixture['item']->id)
                ->count()
        );

        $this->assertSame(
            '0.000',
            (string) $this->fixture['item']
                ->fresh()
                ->stock_quantity
        );
    }

    public function test_parallel_duplicate_approval_creates_one_order(): void
    {
        $actor = $this->fixture['first'];

        $results = $this->approveTogether([
            $actor,
            $actor,
        ]);

        $this->assertSame(
            [true, true],
            array_column($results, 'success')
        );

        $this->assertSingleApproval();

        $this->assertDatabaseHas(
            'purchase_order_approvals',
            [
                'purchase_order_id' => $this->fixture['po']->id,
                'decided_by' => $actor->id,
                'status' => 'approved',
            ]
        );
    }

    public function test_parallel_competing_approvers_have_only_one_winner(): void
    {
        $results = $this->approveTogether([
            $this->fixture['first'],
            $this->fixture['second'],
        ]);

        $winners = array_values(array_filter(
            $results,
            fn (array $result): bool => $result['success']
        ));

        $this->assertCount(1, $winners);

        $this->assertSingleApproval();

        $this->assertDatabaseHas(
            'purchase_order_approvals',
            [
                'purchase_order_id' => $this->fixture['po']->id,
                'decided_by' => $winners[0]['actor_id'],
                'status' => 'approved',
            ]
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixture !== []) {
                DB::transaction(function (): void {
                    $fixture = $this->fixture;

                    $poId = $fixture['po']->id;

                    $fixture['maker']
                        ->notifications()
                        ->delete();

                    foreach (
                        [
                            'orders',
                            'purchase_order_events',
                            'purchase_order_approvals',
                            'purchase_order_cancellations',
                            'purchase_order_taxes',
                            'purchase_order_items',
                        ] as $table
                    ) {
                        DB::table($table)
                            ->where('purchase_order_id', $poId)
                            ->delete();
                    }

                    DB::table('purchase_orders')
                        ->where('id', $poId)
                        ->delete();

                    DB::table('purchase_order_number_sequences')
                        ->whereIn('scope_key', [
                            'prefix:'.$fixture['prefix'],
                            'company:'.$fixture['company']->id,
                        ])
                        ->delete();

                    DB::table('inventory_balances')
                        ->where('item_id', $fixture['item']->id)
                        ->delete();

                    DB::table('items')
                        ->where('id', $fixture['item']->id)
                        ->delete();

                    DB::table('categories')
                        ->where('id', $fixture['category']->id)
                        ->delete();

                    DB::table('suppliers')
                        ->where('id', $fixture['supplier']->id)
                        ->delete();

                    foreach (
                        [
                            $fixture['maker'],
                            $fixture['first'],
                            $fixture['second'],
                        ] as $user
                    ) {
                        $user->syncRoles([]);
                        $user->syncPermissions([]);

                        DB::table('users')
                            ->where('id', $user->id)
                            ->delete();
                    }

                    DB::table('companies')
                        ->where('id', $fixture['company']->id)
                        ->delete();
                    // Hapus role hanya apabila dibuat oleh pengujian ini.
                    if ($fixture['created_role_id'] !== null) {
                        Role::query()
                            ->find($fixture['created_role_id'])
                            ?->delete();
                    }

                    // Hapus permission yang dibuat oleh pengujian ini.
                    foreach ($fixture['created_permission_ids'] as $permissionId) {
                        Permission::query()
                            ->find($permissionId)
                            ?->delete();
                    }

                    app(PermissionRegistrar::class)
                        ->forgetCachedPermissions();
                });
            }
        } finally {
            app(PermissionRegistrar::class)
                ->forgetCachedPermissions();

            parent::tearDown();
        }
    }
}
