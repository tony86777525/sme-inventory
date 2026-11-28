<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

#[Group('mysql')]
class MySqlInventoryContentionTest extends TestCase
{
    private const DOCUMENT_DATE = '2026-11-25';

    public static function cases(): array
    {
        return [
            'same document retried' => ['document', 10, ['posted', 'posted'], '3.000'],
            'different orders competing for stock' => [
                'stock', 10, ['posted', '品號 RACE-A 庫存不足，目前可用庫存 3.000。'], '3.000',
            ],
            'two documents competing for the same order' => [
                'order', 30, ['posted', '品號 RACE-A 累計 7.000，超過來源明細的未交量 3.000。'], '23.000',
            ],
        ];
    }

    #[DataProvider('cases')]
    public function test_concurrent_shipments_serialize_by_the_shared_row(
        string $shared,
        int $openingQuantity,
        array $expected,
        string $remainingStock,
    ): void {
        $this->prepareDatabase();

        $manager = $this->actor('manager');
        $warehouse = $this->actor('warehouse');
        $seller = $this->actor('sales');
        $product = Product::create(['sku' => 'RACE-A', 'name' => '併發測試品號', 'unit' => '件']);
        $customer = Customer::create(['name' => '測試客戶']);
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft(
            $manager,
            'opening',
            self::DOCUMENT_DATE,
            [['product_id' => $product->id, 'quantity' => (string) $openingQuantity]],
        );
        $inventory->post($manager, $opening);

        $firstOrder = $this->confirmedOrder($seller, $product, $customer);
        $secondOrder = $shared === 'stock' ? $this->confirmedOrder($seller, $product, $customer) : $firstOrder;
        $firstDocument = $this->shipment($warehouse, $firstOrder);
        $secondDocument = $shared === 'document' ? $firstDocument : $this->shipment($warehouse, $secondOrder);

        $lockedRow = $shared === 'stock' ? $product->stockBalance()->firstOrFail() : $firstOrder;
        $warehouseId = $warehouse->id;
        $jobs = array_map(fn (int $id): Closure => fn (): string => app(InventoryWorkflow::class)->post(
            User::findOrFail($warehouseId), InventoryDocument::findOrFail($id),
        )->status, [$firstDocument->id, $secondDocument->id]);
        $outcomes = $this->runConcurrently($jobs, $lockedRow);
        sort($outcomes);

        $this->assertSame($expected, $outcomes);
        $this->assertSame($remainingStock, $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame(1, InventoryDocument::query()->where('type', 'shipment')->where('status', 'posted')->count());
        $this->assertSame($shared === 'document' ? 0 : 1, InventoryDocument::query()->where('type', 'shipment')->where('status', 'draft')->count());
        $this->assertSame(2, InventoryMovement::query()->count());

        if ($shared !== 'stock') {
            $this->assertSame('3.000', $firstOrder->lines()->firstOrFail()->remaining_quantity);
        }
    }

    public function test_acceptance_retries_and_conflicting_receipt_serialize_by_purchase_order(): void
    {
        $this->prepareDatabase(rollback: false);
        $buyer = $this->actor('purchasing');
        $warehouse = $this->actor('warehouse');
        $product = Product::create(['sku' => 'RACE-P', 'name' => '同時驗收測試', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '測試供應商']);
        $orders = app(OrderWorkflow::class);
        $inventory = app(InventoryWorkflow::class);
        $order = $orders->confirm($buyer, $orders->saveDraft($buyer, 'purchase', $supplier->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '5'],
        ]));
        $lineId = $order->lines->sole()->id;
        $saveReceipt = fn (string $quantity): InventoryDocument => $inventory->saveDraft(
            $warehouse, 'receipt', self::DOCUMENT_DATE, [['order_line_id' => $lineId, 'quantity' => $quantity]], $order,
        );
        $first = $saveReceipt('4');
        $second = $saveReceipt('6');
        $competing = $saveReceipt('1');
        $inventory->confirmReceipt($warehouse, $first);
        $inventory->confirmReceipt($warehouse, $second);
        $review = ReceiptAcceptance::comparisonFingerprint($inventory->previewPurchaseAcceptance($buyer, $order));

        $accept = fn (): string => app(InventoryWorkflow::class)->acceptPurchase(
            User::findOrFail($buyer->id), Order::findOrFail($order->id), $review,
        )->number;
        $confirm = fn (): string => app(InventoryWorkflow::class)->confirmReceipt(
            User::findOrFail($warehouse->id), InventoryDocument::findOrFail($competing->id),
        )->status;
        [$accepted, $retried, $rejected] = $this->runConcurrently([$accept, $accept, $confirm], $order);

        $this->assertStringStartsWith('AC-', $accepted);
        $this->assertSame($accepted, $retried);
        $this->assertMatchesRegularExpression('/超過來源明細的未交量|尚有未交量/', $rejected);
        $this->assertSame('draft', $competing->fresh()->status);
        $this->assertSame('10.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertDatabaseCount('receipt_acceptances', 1);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    private function prepareDatabase(bool $rollback = true): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('MySQL is required to verify row locks.');
        }

        $this->assertTrue(function_exists('pcntl_fork'), 'Run the concurrency suite in the project PHP container.');
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName(), 'MySQL tests rebuild the dedicated test database.');
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->beforeApplicationDestroyed(function () use ($rollback): void {
            $this->artisan($rollback ? 'migrate:rollback' : 'db:wipe', ['--force' => true])->assertSuccessful();
            RefreshDatabaseState::$migrated = false;
        });
        $this->seed(RoleSeeder::class);

    }

    private function runConcurrently(array $jobs, Order|StockBalance $lockedRow): array
    {
        // Each worker opens its own MySQL connection after the fork.
        DB::disconnect();
        $channels = [];
        $children = [];

        foreach ($jobs as $job) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('Unable to open worker sockets.');
            }

            $channels[] = [$job, ...$pair];
        }

        try {
            foreach ($channels as $index => [$job, $parentSocket, $workerSocket]) {
                $pid = pcntl_fork();

                if ($pid === -1) {
                    throw new RuntimeException('Unable to start a posting worker.');
                }

                if ($pid === 0) {
                    foreach ($channels as $otherIndex => [, $otherParent, $otherWorker]) {
                        fclose($otherParent);

                        if ($otherIndex !== $index) {
                            fclose($otherWorker);
                        }
                    }

                    $this->runInWorker($job, $workerSocket);
                }

                $children[] = $pid;
                stream_set_timeout($parentSocket, 15);
            }

            foreach ($channels as [, $parentSocket, $workerSocket]) {
                fclose($workerSocket);
                $this->assertSame('ready', $this->receive($parentSocket));
            }

            DB::transaction(function () use ($channels, $lockedRow): void {
                $lockedRow->newQuery()->lockForUpdate()->findOrFail($lockedRow->getKey());

                foreach ($channels as [, $parentSocket]) {
                    fwrite($parentSocket, "post\n");
                }

                foreach ($channels as [, $parentSocket]) {
                    $this->assertSame('posting', $this->receive($parentSocket));
                }

                $waiting = array_column($channels, 1);
                $write = $except = null;
                $this->assertSame(0, stream_select($waiting, $write, $except, 0, 100000));
            });

            return array_map(fn (array $channel): string => $this->receive($channel[1]), $channels);
        } finally {
            foreach ($channels as [, $parentSocket, $workerSocket]) {
                if (is_resource($workerSocket)) {
                    fclose($workerSocket);
                }

                fclose($parentSocket);
            }

            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
        }
    }

    private function runInWorker(Closure $job, $socket): never
    {
        try {
            fwrite($socket, "ready\n");

            if (fgets($socket) !== "post\n") {
                throw new RuntimeException('Worker start signal missing.');
            }

            fwrite($socket, "posting\n");
            fwrite($socket, $job()."\n");
        } catch (ValidationException $exception) {
            fwrite($socket, $exception->getMessage()."\n");
        } catch (Throwable $exception) {
            fwrite($socket, $exception::class.': '.$exception->getMessage()."\n");
        } finally {
            fclose($socket);
        }

        exit(0);
    }

    private function receive($socket): string
    {
        $message = fgets($socket);

        if ($message === false) {
            throw new RuntimeException('Posting worker did not report an outcome.');
        }

        return trim($message);
    }

    private function actor(string $role): User
    {
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::where('key', $role)->firstOrFail());

        return $actor->refresh();
    }

    private function confirmedOrder(User $seller, Product $product, Customer $customer): Order
    {
        $orders = app(OrderWorkflow::class);
        $order = $orders->saveDraft($seller, 'sales', $customer->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '5'],
        ]);

        return $orders->confirm($seller, $order);
    }

    private function shipment(User $warehouse, Order $order): InventoryDocument
    {
        return app(InventoryWorkflow::class)->saveDraft(
            $warehouse,
            'shipment',
            self::DOCUMENT_DATE,
            [['order_line_id' => $order->lines->first()->id, 'quantity' => '7']],
            $order,
        );
    }
}
