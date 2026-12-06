<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const DOCUMENT_DATE = '2026-11-25';

    private OrderWorkflow $orders;

    private InventoryWorkflow $inventory;

    private User $buyer;

    private User $warehouse;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->orders = app(OrderWorkflow::class);
        $this->inventory = app(InventoryWorkflow::class);
        $this->buyer = $this->actor('purchasing');
        $this->warehouse = $this->actor('warehouse');
        $this->manager = $this->actor('manager');
    }

    public function test_receipts_from_multiple_deliveries_post_to_the_warehouse_chosen_for_each_line(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '20', '2.1250']]);
        $source = $order->lines->sole();
        $other = Warehouse::create(['code' => 'WH-2', 'name' => '第二倉']);
        $product->update(['name' => '更名子件', 'is_active' => false]);

        $first = $this->fulfillmentDraft($order, [[$source->id, '8']]);
        $this->assertSame('原子件 A', $first->lines->sole()->product_name);
        $this->assertNull($first->warehouse_id);
        $this->inventory->confirmReceipt($this->warehouse, $first);
        $this->inventory->confirmReceipt($this->warehouse, $first);
        $this->assertSame(1, AuditLog::where('action', 'inventory.receipt_confirmed')->count());
        $second = $this->fulfillmentDraft($order, [[$source->id, '12']]);
        $this->inventory->confirmReceipt($this->warehouse, $second);
        $this->assertSame('0.000', $product->stockBalance()->sole()->quantity);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame([$first->id, $second->id], array_column(
            $this->inventory->previewPurchaseAcceptance($this->buyer, $order)['receipts'], 'id',
        ));

        $acceptance = $this->inventory->acceptPurchase($this->buyer, $order, [
            $this->selection($first->lines()->sole()->id),
            $this->selection($second->lines()->sole()->id, $other->id),
        ]);

        $this->assertCount(2, $acceptance->lines);
        $this->assertSame(['17', '26'], $acceptance->lines->pluck('amount')->all());
        $this->assertSame('8.000', $product->stockBalance()->sole()->quantity);
        $this->assertSame('12.000', $product->stockBalances()->where('warehouse_id', $other->id)->sole()->quantity);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 2);

        $this->inventory->reverseAcceptance($this->manager, $acceptance, '更正入庫');
        $this->assertNotNull($acceptance->fresh()->reversed_at);
        $this->assertSame(['0.000', '0.000'], $product->stockBalances()->orderBy('warehouse_id')->pluck('quantity')->all());
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 4);
    }

    public function test_purchase_is_ready_at_creation_and_can_accept_a_partial_delivery(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '10', '5']]);
        $this->assertSame('confirmed', $order->status);
        $receipt = $this->fulfillmentDraft($order, [[$order->lines->sole()->id, '8']]);
        $this->inventory->confirmReceipt($this->warehouse, $receipt);
        $this->assertSame('0.000', $product->stockBalance()->sole()->quantity);
        $this->inventory->acceptPurchase($this->buyer, $order, [$this->selection($receipt->lines()->sole()->id)]);
        $this->assertSame('8.000', $product->stockBalance()->sole()->quantity);
        $this->assertSame('2.000', $order->lines()->sole()->remaining_quantity);
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_warehouse_cannot_post_a_confirmed_receipt(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '20', '5']]);
        $receipt = $this->fulfillmentDraft($order, [[$order->lines->first()->id, '8']]);
        $this->inventory->confirmReceipt($this->warehouse, $receipt);

        $this->expectException(AuthorizationException::class);
        $this->inventory->post($this->warehouse, $receipt);
    }

    public function test_a_reversed_fully_processed_order_returns_to_pending(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '8', '10']]);
        $sourceLine = $order->lines->first();
        $receipt = $this->fulfillmentDraft($order, [[$sourceLine->id, '8']]);

        $this->inventory->confirmReceipt($this->warehouse, $receipt);
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $order, [$this->selection($receipt->lines()->sole()->id)]);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->inventory->reverseAcceptance($this->manager, $acceptance, '更正入庫');

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame('8.000', $sourceLine->fresh()->remaining_quantity);
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);
    }

    public function test_reversal_rolls_back_every_warehouse_when_one_warehouse_lacks_stock(): void
    {
        $product = $this->product('A');
        $otherWarehouse = Warehouse::create(['code' => 'WH-2', 'name' => '第二倉']);
        $purchase = $this->confirmedOrder('purchase', [[$product, '12', '5']]);
        $lineId = $purchase->lines->sole()->id;
        $first = $this->fulfillmentDraft($purchase, [[$lineId, '4']]);
        $second = $this->fulfillmentDraft($purchase, [[$lineId, '8']]);
        $this->inventory->confirmReceipt($this->warehouse, $first);
        $this->inventory->confirmReceipt($this->warehouse, $second);
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $purchase, [
            $this->selection($first->lines()->sole()->id),
            $this->selection($second->lines()->sole()->id, $otherWarehouse->id),
        ]);

        $adjustment = $this->inventory->saveDraft($this->manager, 'adjustment', self::DOCUMENT_DATE,
            [['product_id' => $product->id, 'quantity' => '-6']], reason: '領用測試', warehouseId: $otherWarehouse->id);
        $this->inventory->post($this->manager, $adjustment);

        $this->rejects(fn () => $this->inventory->reverseAcceptance($this->manager, $acceptance, '更正入庫'), '品號 A 庫存不足');

        $this->assertSame(['4.000', '2.000'], $product->stockBalances()->orderBy('warehouse_id')->pluck('quantity')->all());
        $this->assertSame('processed', $first->lines()->sole()->processing_status);
        $this->assertSame('processed', $second->lines()->sole()->processing_status);
        $this->assertSame('fulfilled', $purchase->fresh()->status);
        $this->assertNull($first->reversal()->first());
        $this->assertNull($second->reversal()->first());
        $this->assertNull($acceptance->fresh()->reversed_at);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_competing_receipt_drafts_revalidate_available_quantity_at_confirmation(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '10', '5']]);
        $source = $order->lines()->sole();
        $first = $this->fulfillmentDraft($order, [[$source->id, '6']]);
        $second = $this->fulfillmentDraft($order, [[$source->id, '5']]);

        $this->inventory->confirmReceipt($this->warehouse, $first);
        try {
            $this->inventory->confirmReceipt($this->warehouse, $second);
            $this->fail('The remaining normal quantity must be rechecked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.0.quantity', $exception->errors());
            $this->assertStringContainsString('4.000', $exception->getMessage());
        }

        $this->assertSame('draft', $second->fresh()->status);
        $this->assertSame('5.000', $second->lines()->sole()->quantity);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('6.000', $order->confirmedReceiptQuantities()->get($source->id));
    }

    public function test_normal_receipt_limit_accounts_for_pending_and_accepted_quantities(): void
    {
        $product = $this->product('LIMIT');
        $order = $this->confirmedOrder('purchase', [[$product, '100', '5']]);
        $source = $order->lines()->sole();
        $first = $this->fulfillmentDraft($order, [[$source->id, '60']]);
        $this->inventory->confirmReceipt($this->warehouse, $first);

        foreach ([false, true] as $accepted) {
            if ($accepted) {
                $this->inventory->acceptPurchase($this->buyer, $order, [$this->selection($first->lines()->sole()->id)]);
            }
            try {
                $this->fulfillmentDraft($order, [[$source->id, '40.001']]);
                $this->fail('Normal receipts must fit the remaining delivery quantity.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('lines.0.quantity', $exception->errors());
                $this->assertStringContainsString('40.000', $exception->getMessage());
            }
        }

        $last = $this->fulfillmentDraft($order, [[$source->id, '40']]);
        $this->inventory->confirmReceipt($this->warehouse, $last);
        $this->assertSame('40.000', $last->lines()->sole()->quantity);
    }

    public function test_each_source_allows_one_normal_and_one_special_line_with_a_preserved_suggestion(): void
    {
        $product = $this->product('EXPLICIT');
        $order = $this->confirmedOrder('purchase', [[$product, '100', '5']]);
        $id = $order->lines()->sole()->id;
        foreach (['gift'] as $handling) {
            $receipt = $this->inventory->saveDraft($this->warehouse, 'receipt', self::DOCUMENT_DATE, [
                ['order_line_id' => $id, 'quantity' => '100'],
                ['order_line_id' => $id, 'quantity' => '10', 'suggested_handling' => $handling],
            ], $order);
            $this->assertSame(['normal', $handling], $receipt->lines->pluck('suggested_handling')->all());
            $this->inventory->confirmReceipt($this->warehouse, $receipt);
            $preview = $this->inventory->previewPurchaseAcceptance($this->buyer, $order);
            $this->assertSame($handling, $preview['receipts'][0]['lines'][1]['suggested_handling']);
            $this->assertSame(['100.000', '10.000'], $receipt->lines()->pluck('quantity')->all());
            $this->inventory->void($this->warehouse, $receipt, '確認下一種處理方式');
        }

        foreach ([
            [['order_line_id' => $id, 'quantity' => '10', 'suggested_handling' => 'increase']],
            [['order_line_id' => $id, 'quantity' => '10', 'suggested_handling' => 'defer']],
            [['order_line_id' => $id, 'quantity' => '50'], ['order_line_id' => $id, 'quantity' => '50']],
            [['order_line_id' => $id, 'quantity' => '5', 'suggested_handling' => 'gift'], ['order_line_id' => $id, 'quantity' => '5', 'suggested_handling' => 'gift']],
        ] as $rows) {
            try {
                $this->inventory->saveDraft($this->warehouse, 'receipt', self::DOCUMENT_DATE, $rows, $order);
                $this->fail('Duplicate normal or special rows must be rejected.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('inventory_movements', 0);
            }
        }
    }

    public function test_opening_adjustment_and_reversal_use_only_effective_stock_movements(): void
    {
        $product = $this->product('A');
        $opening = $this->stockDraft('opening', $product, '30');
        $secondOpening = $this->stockDraft('opening', $product, '1');
        $this->inventory->post($this->manager, $opening);
        $this->inventory->post($this->manager, $this->stockDraft('adjustment', $product, '-2'));

        $this->rejects(fn () => $this->inventory->post($this->manager, $secondOpening), '已有有效庫存異動');
        $this->rejects(
            fn () => $this->inventory->post($this->manager, $this->stockDraft('adjustment', $product, '-29')),
            '庫存不足',
        );
        $this->rejects(fn () => $this->inventory->reverse($this->manager, $opening, '更正期初'), '庫存不足');

        $this->assertSame('28.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('posted', $opening->fresh()->status);
        $this->assertSame('draft', $secondOpening->fresh()->status);
        $this->assertSame(2, InventoryMovement::query()->count());

        $replacementProduct = $this->product('B');
        $oldOpening = $this->stockDraft('opening', $replacementProduct, '8');
        $newOpening = $this->stockDraft('opening', $replacementProduct, '6');
        $this->inventory->post($this->manager, $oldOpening);
        $this->inventory->reverse($this->manager, $oldOpening, '更正期初');
        $this->inventory->post($this->manager, $newOpening);

        $this->assertSame('6.000', $replacementProduct->stockBalance()->firstOrFail()->quantity);
    }

    public function test_purchase_amount_is_rounded_per_line(): void
    {
        $product = $this->product('A');
        $supplier = Supplier::create(['name' => '供應商']);
        $order = $this->orders->saveDraft($this->buyer, 'purchase', $supplier->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '0.500', 'unit_price' => '0.9800'],
            ['product_id' => $product->id, 'quantity' => '0.500', 'unit_price' => '1.0000'],
        ]);
        $this->assertSame(['0', '1'], $order->lines->pluck('amount')->all());
        $this->assertSame('1', $order->total_amount);

    }

    public function test_order_and_inventory_service_operations_enforce_actor_permissions(): void
    {
        $product = $this->product('A');
        $opening = $this->stockDraft('opening', $product, '10');

        $this->expectException(AuthorizationException::class);
        $this->inventory->post($this->warehouse, $opening);
    }

    private function selection(int $receiptLineId, ?int $warehouseId = null): array
    {
        return ['receipt_line_id' => $receiptLineId, 'handling' => 'normal', 'warehouse_id' => $warehouseId ?? Warehouse::defaultId()];
    }

    private function confirmedOrder(string $type, array $lines): Order
    {
        $actor = $this->buyer;
        $party = Supplier::create(['name' => '供應商']);
        $order = $this->orders->saveDraft($actor, $type, $party->id, self::DOCUMENT_DATE, array_map(
            fn (array $line): array => [
                'product_id' => $line[0]->id,
                'quantity' => $line[1],
                'unit_price' => $line[2],
            ],
            $lines,
        ));

        return $order;
    }

    private function fulfillmentDraft(Order $order, array $lines, ?int $warehouseId = null): InventoryDocument
    {
        return $this->inventory->saveDraft(
            $this->warehouse,
            'receipt',
            self::DOCUMENT_DATE,
            array_map(fn (array $line): array => ['order_line_id' => $line[0], 'quantity' => $line[1]], $lines),
            $order,
            warehouseId: $warehouseId,
        );
    }

    private function stockDraft(string $type, Product $product, string $quantity): InventoryDocument
    {
        return $this->inventory->saveDraft(
            $this->manager,
            $type,
            self::DOCUMENT_DATE,
            [['product_id' => $product->id, 'quantity' => $quantity]],
            reason: $type === 'adjustment' ? '數量更正' : null,
        );
    }

    private function product(string $sku): Product
    {
        return Product::create(['sku' => $sku, 'name' => "原子件 {$sku}", 'unit' => '件']);
    }

    private function actor(string $role): User
    {
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::where('key', $role)->firstOrFail());

        return $actor->refresh();
    }

    private function rejects(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('The workflow should reject this operation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
