<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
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

    private User $seller;

    private User $warehouse;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->orders = app(OrderWorkflow::class);
        $this->inventory = app(InventoryWorkflow::class);
        $this->buyer = $this->actor('purchasing');
        $this->seller = $this->actor('sales');
        $this->warehouse = $this->actor('warehouse');
        $this->manager = $this->actor('manager');
    }

    public function test_purchase_is_received_in_batches_and_uses_frozen_master_data(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '20', '2.1250']]);
        $sourceLine = $order->lines->first();
        $product->update(['name' => '更名商品', 'is_active' => false]);
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);

        $first = $this->fulfillmentDraft($order, [[$sourceLine->id, '8']]);
        $this->assertSame('原商品 A', $first->lines->first()->product_name);
        $this->assertSame('17', $first->lines->first()->amount);
        $this->rejects(fn () => $this->inventory->post($this->seller, $first), '只有待過帳');
        $this->assertSame(InventoryDocument::PENDING_POST, $this->inventory->confirmReceipt($this->warehouse, $first)->status);
        $this->inventory->confirmReceipt($this->warehouse, $first);
        $this->assertSame(1, AuditLog::where('action', 'inventory.receipt_confirmed')->count());
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('20.000', $sourceLine->fresh()->remaining_quantity);
        $this->rejects(fn () => $this->inventory->post($this->seller, $first), '建立驗收單');
        $acceptance = $this->inventory->createAcceptance($this->seller, $first);
        $this->assertSame($acceptance->id, $this->inventory->createAcceptance($this->seller, $first)->id);
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->inventory->acceptReceipt($this->seller, $acceptance);
        $this->inventory->acceptReceipt($this->seller, $acceptance);
        $this->assertSame('20.000', $acceptance->fresh()->comparison[0]['remaining']);
        $this->assertSame('8.000', $acceptance->fresh()->comparison[0]['received']);

        $this->assertSame('8.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('12.000', $sourceLine->fresh()->remaining_quantity);
        $this->assertSame('confirmed', $order->fresh()->status);

        $second = $this->fulfillmentDraft($order, [[$sourceLine->id, '12']]);
        $this->assertSame('26', $second->lines->first()->amount);
        $this->receive($second);

        $this->assertSame('20.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('0.000', $sourceLine->fresh()->remaining_quantity);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertCount(2, $order->inventoryDocuments);
        $this->assertSame(2, InventoryMovement::query()->count());
    }

    public function test_receipt_returned_from_posting_can_be_voided_after_its_order_is_closed(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '20', '5']]);
        $receipt = $this->fulfillmentDraft($order, [[$order->lines->first()->id, '8']]);
        $this->inventory->confirmReceipt($this->warehouse, $receipt);
        $acceptance = $this->inventory->createAcceptance($this->seller, $receipt);
        $this->orders->close($this->manager, $order, '取消剩餘採購');

        $this->rejects(fn () => $this->inventory->acceptReceipt($this->seller, $acceptance), '來源訂單已結清');
        $this->assertSame('draft', $receipt->fresh()->status);
        $result = $this->inventory->void($this->warehouse, $receipt, '來源訂單已結清');
        $this->assertSame('void', $result->status);
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame(0, InventoryMovement::count());
        $this->assertSame('來源訂單已結清', AuditLog::where('action', 'inventory.voided')->sole()->data['reason']);
        $this->assertSame('void', $this->inventory->void($this->warehouse, $receipt, '重送')->status);
        $this->assertSame(1, AuditLog::where('action', 'inventory.voided')->count());
        $this->rejects(fn () => $this->inventory->post($this->seller, $receipt), '只有待過帳');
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

    public function test_closed_order_keeps_closed_quantity_after_reversing_a_shipment(): void
    {
        $product = $this->product('A');
        $this->inventory->post($this->manager, $this->stockDraft('opening', $product, '30'));
        $order = $this->confirmedOrder('sales', [[$product, '20', '5']]);
        $this->assertSame('30.000', $product->stockBalance()->firstOrFail()->quantity);

        $sourceLine = $order->lines->first();
        $shipment = $this->fulfillmentDraft($order, [[$sourceLine->id, '12']]);
        $this->inventory->post($this->warehouse, $shipment);

        $this->assertSame('18.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('12.000', $sourceLine->fresh()->processed_quantity);
        $this->assertSame('8.000', $sourceLine->fresh()->remaining_quantity);

        $closed = $this->orders->close($this->manager, $order, '餘量取消');
        $this->assertSame('8.000', $closed->lines->first()->closed_quantity);
        $this->assertSame('0.000', $closed->lines->first()->remaining_quantity);
        $this->assertSame('18.000', $product->stockBalance()->firstOrFail()->quantity);

        $reversal = $this->inventory->reverse($this->manager, $shipment, '原單錯誤');
        $retry = $this->inventory->reverse($this->manager, $shipment, '重送');

        $this->assertTrue($reversal->is($retry));
        $this->assertSame('原單錯誤', $retry->reason);
        $this->assertSame('30.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('closed', $order->fresh()->status);
        $this->assertSame('0.000', $sourceLine->fresh()->processed_quantity);
        $this->assertSame('8.000', $sourceLine->fresh()->closed_quantity);
        $this->assertSame('0.000', $sourceLine->fresh()->remaining_quantity);
        $this->assertTrue($reversal->original->is($shipment));
        $this->assertTrue($shipment->fresh()->reversal->is($reversal));
        $this->assertSame('12.000', $reversal->lines->first()->movement->quantity);
        $this->assertSame('-12.000', $reversal->lines->first()->movement->original->quantity);
        $this->assertSame(1, AuditLog::query()->where('action', 'inventory.reversed')->count());
    }

    public function test_a_reversed_fully_processed_order_returns_to_pending(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '8', '10']]);
        $sourceLine = $order->lines->first();
        $receipt = $this->fulfillmentDraft($order, [[$sourceLine->id, '8']]);

        $this->receive($receipt);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->inventory->reverse($this->manager, $receipt, '更正入庫');

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame('8.000', $sourceLine->fresh()->remaining_quantity);
        $this->assertSame('0.000', $product->stockBalance()->firstOrFail()->quantity);
    }

    public function test_receipt_cannot_be_reversed_after_a_shipment_consumes_its_stock(): void
    {
        $product = $this->product('A');
        $purchase = $this->confirmedOrder('purchase', [[$product, '8', '5']]);
        $receipt = $this->fulfillmentDraft($purchase, [[$purchase->lines->first()->id, '8']]);
        $this->receive($receipt);

        $sale = $this->confirmedOrder('sales', [[$product, '6', '9']]);
        $shipment = $this->fulfillmentDraft($sale, [[$sale->lines->first()->id, '6']]);
        $this->inventory->post($this->warehouse, $shipment);

        $this->rejects(fn () => $this->inventory->reverse($this->manager, $receipt, '更正入庫'), '品號 A 庫存不足');

        $this->assertSame('2.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('posted', $receipt->fresh()->status);
        $this->assertSame('fulfilled', $purchase->fresh()->status);
        $this->assertNull($receipt->reversal()->first());
        $this->assertSame(2, InventoryMovement::query()->count());
    }

    public function test_stock_shortage_rolls_back_every_line_of_the_shipment(): void
    {
        $available = $this->product('A');
        $empty = $this->product('B');
        $this->inventory->post($this->manager, $this->stockDraft('opening', $available, '10'));
        $order = $this->confirmedOrder('sales', [[$available, '2', '5'], [$empty, '1', '6']]);
        $shipment = $this->fulfillmentDraft($order, [[$order->lines[0]->id, '2'], [$order->lines[1]->id, '1']]);

        $this->rejects(fn () => $this->inventory->post($this->warehouse, $shipment), '品號 B 庫存不足');

        $this->assertSame('draft', $shipment->fresh()->status);
        $this->assertSame('10.000', $available->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('0.000', $empty->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('0.000', $order->lines->first()->fresh()->processed_quantity);
        $this->assertSame(1, InventoryMovement::query()->count());
    }

    public function test_stock_limits_aggregate_distinct_order_lines_for_the_same_product(): void
    {
        $product = $this->product('X');
        $this->inventory->post($this->manager, $this->stockDraft('opening', $product, '10'));
        $order = $this->confirmedOrder('sales', [[$product, '8', '5'], [$product, '8', '6']]);
        $shipment = $this->fulfillmentDraft($order, [[$order->lines[0]->id, '6'], [$order->lines[1]->id, '6']]);

        $this->rejects(fn () => $this->inventory->post($this->warehouse, $shipment), '品號 X 庫存不足');

        $this->assertSame('draft', $shipment->fresh()->status);
        $this->assertSame('10.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame(1, InventoryMovement::query()->count());
    }

    public function test_post_rechecks_aggregate_quantity_and_returns_receipt_for_warehouse_correction(): void
    {
        $product = $this->product('A');
        $order = $this->confirmedOrder('purchase', [[$product, '10', '5']]);
        $sourceLine = $order->lines->first();
        $draft = $this->fulfillmentDraft($order, [[$sourceLine->id, '3'], [$sourceLine->id, '3']]);
        $this->inventory->confirmReceipt($this->warehouse, $draft);
        $competing = $this->fulfillmentDraft($order, [[$sourceLine->id, '5']]);
        $this->receive($competing);

        $acceptance = $this->inventory->createAcceptance($this->seller, $draft);
        $oldReview = ReceiptAcceptance::comparisonFingerprint($acceptance->currentComparison());
        $this->rejects(fn () => $this->inventory->acceptReceipt($this->seller, $acceptance), '超過來源明細的未交量 5.000');
        $this->assertNull($acceptance->fresh()->accepted_at);

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame('5.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('5.000', $sourceLine->fresh()->remaining_quantity);

        $correction = $this->inventory->saveDraft($this->warehouse, 'receipt', self::DOCUMENT_DATE, [
            ['order_line_id' => $sourceLine->id, 'quantity' => '5'],
        ], $order, document: $draft);
        $this->inventory->confirmReceipt($this->warehouse, $correction);
        $this->rejects(fn () => $this->inventory->acceptReceipt($this->seller, $acceptance, $oldReview), '重新比對');
        $this->assertSame(InventoryDocument::PENDING_POST, $correction->fresh()->status);
        $review = ReceiptAcceptance::comparisonFingerprint($acceptance->fresh()->currentComparison());
        $this->inventory->acceptReceipt($this->seller, $acceptance, $review);
        $this->assertSame('10.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertSame(2, InventoryMovement::count());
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

    public function test_amount_is_rounded_per_line_and_voiding_a_draft_keeps_the_record(): void
    {
        $product = $this->product('A');
        $customer = Customer::create(['name' => '客戶']);
        $order = $this->orders->saveDraft($this->seller, 'sales', $customer->id, self::DOCUMENT_DATE, [
            ['product_id' => $product->id, 'quantity' => '0.500', 'unit_price' => '0.9800'],
            ['product_id' => $product->id, 'quantity' => '0.500', 'unit_price' => '1.0000'],
        ]);
        $this->assertSame(['0', '1'], $order->lines->pluck('amount')->all());
        $this->assertSame('1', $order->total_amount);

        $voided = $this->orders->void($this->seller, $order, '重複輸入');
        $this->assertSame('void', $voided->status);
        $this->assertSame('重複輸入', $voided->void_reason);
        $this->assertCount(2, $voided->lines);
    }

    public function test_order_and_inventory_service_operations_enforce_actor_permissions(): void
    {
        $product = $this->product('A');
        $opening = $this->stockDraft('opening', $product, '10');

        $this->expectException(AuthorizationException::class);
        $this->inventory->post($this->warehouse, $opening);
    }

    private function receive(InventoryDocument $receipt): void
    {
        $this->inventory->confirmReceipt($this->warehouse, $receipt);
        $this->inventory->acceptReceipt($this->seller, $this->inventory->createAcceptance($this->seller, $receipt));
    }

    private function confirmedOrder(string $type, array $lines): Order
    {
        $actor = $type === 'purchase' ? $this->buyer : $this->seller;
        $party = $type === 'purchase'
            ? Supplier::create(['name' => '供應商'])
            : Customer::create(['name' => '客戶']);
        $order = $this->orders->saveDraft($actor, $type, $party->id, self::DOCUMENT_DATE, array_map(
            fn (array $line): array => [
                'product_id' => $line[0]->id,
                'quantity' => $line[1],
                'unit_price' => $line[2],
            ],
            $lines,
        ));

        return $this->orders->confirm($actor, $order);
    }

    private function fulfillmentDraft(Order $order, array $lines): InventoryDocument
    {
        return $this->inventory->saveDraft(
            $this->warehouse,
            $order->type === 'purchase' ? 'receipt' : 'shipment',
            self::DOCUMENT_DATE,
            array_map(fn (array $line): array => ['order_line_id' => $line[0], 'quantity' => $line[1]], $lines),
            $order,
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
        return Product::create(['sku' => $sku, 'name' => "原商品 {$sku}", 'unit' => '件']);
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
