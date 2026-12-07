<?php

namespace Tests\Feature;

use App\Models\InventoryMovement;
use App\Models\MaterialDocument;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\ManufacturingWorkflow;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

#[Group('mysql')]
class MySqlManufacturingContentionTest extends TestCase
{
    private const DATE = '2026-12-06';

    public function test_concurrent_confirmation_of_one_issue_posts_its_inventory_once(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $issue = $this->issue($issuer, $part, $store, '7');
        $jobs = array_map(fn (): Closure => fn (): string => app(ManufacturingWorkflow::class)->confirmMaterialDocument(
            User::findOrFail($warehouse->id), MaterialDocument::findOrFail($issue->id),
        )->status, [1, 2]);
        $results = $this->runConcurrently($jobs, $issue);
        $this->assertSame(['posted', 'posted'], $results, implode(' / ', $results));
        $this->assertSame('3.000', $this->stock($part, $store));
        $this->assertSame(1, InventoryMovement::whereNotNull('material_document_line_id')->count());
    }

    public function test_concurrent_issues_for_different_documents_cannot_overdraw_the_same_stock(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $issues = [$this->issue($issuer, $part, $store, '7'), $this->issue($issuer, $part, $store, '7')];
        $jobs = array_map(fn (MaterialDocument $issue): Closure => fn (): string => app(ManufacturingWorkflow::class)->confirmMaterialDocument(
            User::findOrFail($warehouse->id), MaterialDocument::findOrFail($issue->id),
        )->status, $issues);
        $balance = StockBalance::where('product_id', $part->id)->where('warehouse_id', $store->id)->sole();
        $results = $this->runConcurrently($jobs, $balance);
        $this->assertCount(1, array_filter($results, fn (string $result): bool => $result === 'posted'), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:')), implode(' / ', $results));
        $this->assertSame('3.000', $this->stock($part, $store));
        $this->assertSame(1, InventoryMovement::whereNotNull('material_document_line_id')->count());
        $this->assertSame(1, MaterialDocument::where('status', 'submitted')->count());
    }

    public function test_concurrent_returns_cannot_restore_more_than_the_original_issue(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $this->issue($issuer, $part, $store, '10');
        $workflow->confirmMaterialDocument($warehouse, $issue);
        $returns = [];
        foreach (range(1, 2) as $index) {
            $return = $workflow->saveMaterialDocument($issuer, 'return', self::DATE, [[
                'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => '7',
            ]], returnOf: $issue);
            $returns[] = $workflow->submitMaterialDocument($issuer, $return);
        }
        $jobs = array_map(fn (MaterialDocument $return): Closure => fn (): string => app(ManufacturingWorkflow::class)->confirmMaterialDocument(
            User::findOrFail($warehouse->id), MaterialDocument::findOrFail($return->id),
        )->status, $returns);
        $results = $this->runConcurrently($jobs, $issue);
        $this->assertCount(1, array_filter($results, fn (string $result): bool => $result === 'posted'), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:')), implode(' / ', $results));
        $this->assertSame('7.000', $this->stock($part, $store));
        $this->assertSame(2, InventoryMovement::whereNotNull('material_document_line_id')->count());
        $this->assertSame(1, MaterialDocument::where('type', 'return')->where('status', 'submitted')->count());
    }

    public function test_concurrent_reversal_of_one_issue_creates_one_compensating_movement(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $manager = $this->actor('manager');
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $this->issue($issuer, $part, $store, '7');
        $workflow->confirmMaterialDocument($warehouse, $issue);
        $jobs = array_map(fn (): Closure => fn (): string => app(ManufacturingWorkflow::class)->reverseMaterialDocument(
            User::findOrFail($manager->id), MaterialDocument::findOrFail($issue->id), '並行重試沖銷',
        )->status, [1, 2]);
        $results = $this->runConcurrently($jobs, $issue);
        $this->assertSame(['reversed', 'reversed'], $results, implode(' / ', $results));
        $this->assertSame('10.000', $this->stock($part, $store));
        $this->assertSame(1, InventoryMovement::whereNotNull('reversal_of_id')->count());
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_issue_reversal_and_return_confirmation_serialize_on_the_original_issue(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $manager = $this->actor('manager');
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $this->issue($issuer, $part, $store, '10');
        $workflow->confirmMaterialDocument($warehouse, $issue);
        $return = $workflow->saveMaterialDocument($issuer, 'return', self::DATE, [[
            'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => '4',
        ]], returnOf: $issue);
        $workflow->submitMaterialDocument($issuer, $return);
        $jobs = [
            fn (): string => app(ManufacturingWorkflow::class)->reverseMaterialDocument(
                User::findOrFail($manager->id), MaterialDocument::findOrFail($issue->id), '原領料更正',
            )->status,
            fn (): string => app(ManufacturingWorkflow::class)->confirmMaterialDocument(
                User::findOrFail($warehouse->id), MaterialDocument::findOrFail($return->id),
            )->status,
        ];
        $results = $this->runConcurrently($jobs, $issue);
        $this->assertCount(1, array_filter($results, fn (string $result): bool => in_array($result, ['posted', 'reversed'], true)), implode(' / ', $results));
        $this->assertCount(1, array_filter($results, fn (string $result): bool => str_starts_with($result, 'validation:')), implode(' / ', $results));
        if ($issue->fresh()->status === 'reversed') {
            $this->assertSame('submitted', $return->fresh()->status);
            $this->assertSame('10.000', $this->stock($part, $store));
        } else {
            $this->assertSame('posted', $issue->fresh()->status);
            $this->assertSame('posted', $return->fresh()->status);
            $this->assertSame('4.000', $this->stock($part, $store));
        }
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_return_reversal_and_another_return_never_exceed_the_issue_cap(): void
    {
        $this->prepareDatabase();
        [$issuer, $warehouse, $part, $store] = $this->fixture();
        $manager = $this->actor('manager');
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $this->issue($issuer, $part, $store, '10');
        $workflow->confirmMaterialDocument($warehouse, $issue);
        $returns = [];
        foreach (range(1, 2) as $index) {
            $return = $workflow->saveMaterialDocument($issuer, 'return', self::DATE, [[
                'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => '7',
            ]], returnOf: $issue);
            $returns[] = $workflow->submitMaterialDocument($issuer, $return);
        }
        [$first, $second] = $returns;
        $workflow->confirmMaterialDocument($warehouse, $first);
        $jobs = [
            fn (): string => app(ManufacturingWorkflow::class)->reverseMaterialDocument(
                User::findOrFail($manager->id), MaterialDocument::findOrFail($first->id), '重新登錄退料',
            )->status,
            fn (): string => app(ManufacturingWorkflow::class)->confirmMaterialDocument(
                User::findOrFail($warehouse->id), MaterialDocument::findOrFail($second->id),
            )->status,
        ];
        $results = $this->runConcurrently($jobs, $issue);
        $this->assertSame('reversed', $results[0], implode(' / ', $results));
        $this->assertTrue($results[1] === 'posted' || str_starts_with($results[1], 'validation:'), implode(' / ', $results));
        $this->assertSame('reversed', $first->fresh()->status);
        $this->assertSame('posted', $issue->fresh()->status);
        $expectedStock = $second->fresh()->status === 'posted' ? '7.000' : '0.000';
        $this->assertSame($expectedStock, $this->stock($part, $store));
        $this->assertSame($expectedStock === '7.000' ? '3.000' : '10.000', $issue->fresh()->returnableLines()[0]['quantity']);
        $this->assertSame(1, InventoryMovement::whereNotNull('reversal_of_id')->count());
    }

    private function prepareDatabase(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('MySQL is required to verify row locks.');
        }
        $this->assertTrue(function_exists('pcntl_fork'));
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('db:wipe', ['--force' => true])->assertSuccessful();
            RefreshDatabaseState::$migrated = false;
        });
        $this->seed(RoleSeeder::class);
    }

    private function fixture(): array
    {
        $issuer = $this->actor('material_issuer');
        $warehouse = $this->actor('warehouse');
        $manager = $this->actor('manager');
        $store = Warehouse::create(['code' => 'RACE-MATERIAL', 'name' => '並行測試倉']);
        $part = Product::create(['sku' => 'RACE-PART', 'name' => '並行領料子件', 'unit' => '個']);
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($manager, 'opening', self::DATE, [[
            'product_id' => $part->id, 'quantity' => '10',
        ]], warehouseId: $store->id);
        $inventory->post($manager, $opening);

        return [$issuer, $warehouse, $part, $store];
    }

    private function issue(User $issuer, Product $part, Warehouse $store, string $quantity): MaterialDocument
    {
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $workflow->saveMaterialDocument($issuer, 'issue', self::DATE, [[
            'product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => $quantity,
        ]]);

        return $workflow->submitMaterialDocument($issuer, $issue);
    }

    private function stock(Product $part, Warehouse $store): string
    {
        return StockBalance::where('product_id', $part->id)->where('warehouse_id', $store->id)->sole()->quantity;
    }

    private function runConcurrently(array $jobs, Model $lockedRow): array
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
        $actor->roles()->attach(Role::where('key', $role)->sole());

        return $actor->refresh();
    }
}
