<?php

namespace Tests\Feature;

use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

#[Group('mysql')]
class MySqlInventoryContentionTest extends TestCase
{
    private const DOCUMENT_DATE = '2026-11-25';

    public function test_two_buyers_cannot_post_the_same_receipt_line_even_with_different_warehouses(): void
    {
        $this->prepareDatabase();
        $buyer = $this->actor('purchasing');
        $warehouse = $this->actor('warehouse');
        $product = Product::create(['sku' => 'RACE-P', 'name' => '同時驗收測試', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '測試供應商']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '5'],
        ]);
        $inventory = app(InventoryWorkflow::class);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', self::DOCUMENT_DATE, [
            ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '7'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);
        $receiptLine = $receipt->lines()->sole();
        $branch = Warehouse::create(['code' => 'BRANCH', 'name' => '分倉']);
        $jobs = array_map(fn (int $warehouseId): Closure => fn (): string => app(InventoryWorkflow::class)->acceptPurchase(
            User::findOrFail($buyer->id), Order::findOrFail($order->id),
            [['receipt_line_id' => $receiptLine->id, 'handling' => 'normal', 'warehouse_id' => $warehouseId]],
        )->number, [Warehouse::defaultId(), $branch->id]);

        $results = $this->runConcurrently($jobs, $order);
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'AC-')), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:')), implode(' / ', $results));
        $this->assertDatabaseCount('receipt_acceptance_lines', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertSame('7.000', InventoryMovement::query()->sole()->quantity);
        $this->assertSame('7.000', $order->lines()->sole()->processed_quantity);
        $this->assertSame('processed', $receiptLine->fresh()->processing_status);
    }

    public function test_concurrent_receipt_confirmations_cannot_reserve_more_than_the_order_quantity(): void
    {
        $this->prepareDatabase();
        $buyer = $this->actor('purchasing');
        $warehouse = $this->actor('warehouse');
        $product = Product::create(['sku' => 'RACE-RECEIPT', 'name' => '同時收料測試', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '測試供應商']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '5'],
        ]);
        $inventory = app(InventoryWorkflow::class);
        $drafts = [];
        foreach (range(1, 2) as $index) {
            $drafts[] = $inventory->saveDraft($warehouse, 'receipt', self::DOCUMENT_DATE, [
                ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '60'],
            ], $order);
        }
        $jobs = array_map(fn (InventoryDocument $receipt): Closure => fn (): string => app(InventoryWorkflow::class)->confirmReceipt(
            User::findOrFail($warehouse->id), InventoryDocument::findOrFail($receipt->id),
        )->status, $drafts);
        $results = $this->runConcurrently($jobs, $order);

        $this->assertCount(1, array_filter($results, fn (string $result): bool => $result === InventoryDocument::PENDING_POST), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:') && str_contains($result, '40.000')), implode(' / ', $results));
        $this->assertSame('60.000', $order->confirmedReceiptQuantities()->sole());
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(1, InventoryDocument::where('status', 'draft')->count());
        $this->assertSame(2, InventoryDocument::find($drafts[0]->id)->lines()->count() + InventoryDocument::find($drafts[1]->id)->lines()->count());
    }

    public function test_concurrent_acceptances_create_only_one_supplement_and_one_physical_posting(): void
    {
        $this->prepareDatabase();
        $buyer = $this->actor('purchasing');
        $receiver = $this->actor('warehouse');
        $product = Product::create(['sku' => 'RACE-SUP', 'name' => '同時補單子件', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '補單供應商']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '5'],
        ]);
        $workflow = app(InventoryWorkflow::class);
        $receipt = $workflow->confirmReceipt($receiver, $workflow->saveDraft($receiver, 'receipt', self::DOCUMENT_DATE, [
            ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
        ], $order));
        $lineId = $receipt->lines()->sole()->id;
        $warehouseId = Warehouse::defaultId();
        $jobs = array_map(fn (): Closure => fn (): string => app(InventoryWorkflow::class)->acceptPurchase(
            User::findOrFail($buyer->id), Order::findOrFail($order->id),
            [['receipt_line_id' => $lineId, 'handling' => 'defer', 'warehouse_id' => $warehouseId]],
        )->number, [1, 2]);

        $results = $this->runConcurrently($jobs, $order);
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'AC-')), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:')), implode(' / ', $results));
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('receipt_acceptances', 2);
        $this->assertDatabaseCount('receipt_acceptance_lines', 2);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertSame('10.000', $product->stockBalance()->sole()->quantity);
        $this->assertSame('fulfilled', $order->supplements()->sole()->status);
        $this->assertSame('processed', $receipt->lines()->sole()->processing_status);
    }

    private function prepareDatabase(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('MySQL is required to verify row locks.');
        }

        $this->assertTrue(function_exists('pcntl_fork'), 'Run the concurrency suite in the project PHP container.');
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName(), 'MySQL tests rebuild the dedicated test database.');
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('db:wipe', ['--force' => true])->assertSuccessful();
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
            fwrite($socket, 'validation:'.$exception->getMessage()."\n");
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
}
