<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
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
                'order', 30, ['posted', '品號 RACE-A 本單合計 7.000，超過來源明細的未交量 3.000。'], '23.000',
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
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('MySQL is required to verify row locks.');
        }

        $this->assertTrue(function_exists('pcntl_fork'), 'Run the concurrency suite in the project PHP container.');
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName(), 'MySQL tests rebuild the dedicated test database.');
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:rollback', ['--force' => true])->assertSuccessful();
            RefreshDatabaseState::$migrated = false;
        });
        $this->seed(RoleSeeder::class);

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
        $outcomes = $this->postConcurrently($warehouse->id, [$firstDocument->id, $secondDocument->id], $lockedRow);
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

    private function postConcurrently(int $actorId, array $documentIds, Order|StockBalance $lockedRow): array
    {
        // Each worker opens its own MySQL connection after the fork.
        DB::disconnect();
        $channels = [];
        $children = [];

        foreach ($documentIds as $id) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('Unable to open worker sockets.');
            }

            $channels[] = [$id, ...$pair];
        }

        try {
            foreach ($channels as $index => [$documentId, $parentSocket, $workerSocket]) {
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

                    $this->postInWorker($actorId, $documentId, $workerSocket);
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

    private function postInWorker(int $actorId, int $documentId, $socket): never
    {
        try {
            $actor = User::findOrFail($actorId);
            $document = InventoryDocument::findOrFail($documentId);
            fwrite($socket, "ready\n");

            if (fgets($socket) !== "post\n") {
                throw new RuntimeException('Worker start signal missing.');
            }

            fwrite($socket, "posting\n");
            $result = app(InventoryWorkflow::class)->post($actor, $document);
            fwrite($socket, $result->status."\n");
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
