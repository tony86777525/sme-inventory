<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\AuditLog;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseOrderChangesTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-11-28';

    private InventoryWorkflow $inventory;

    private User $buyer;

    private User $warehouse;

    private Order $order;

    private InventoryDocument $receipt;

    private InventoryDocumentLine $normal;

    private InventoryDocumentLine $excess;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->seed(RoleSeeder::class);
        $this->buyer = $this->account('purchasing');
        $this->warehouse = $this->account('warehouse');
        $product = Product::create(['sku' => 'PO-CHANGE', 'name' => '採購測試子件', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '採購測試供應商']);
        $this->order = app(OrderWorkflow::class)->saveDraft($this->buyer, 'purchase', $supplier->id, self::DATE, [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '100'],
        ]);
        $this->inventory = app(InventoryWorkflow::class);
        $this->receipt = $this->inventory->saveDraft($this->warehouse, 'receipt', self::DATE, [
            ['order_line_id' => $this->order->lines()->sole()->id, 'quantity' => '100'],
            ['order_line_id' => $this->order->lines()->sole()->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
        ], $this->order);
        $this->inventory->confirmReceipt($this->warehouse, $this->receipt);
        $this->normal = $this->receipt->lines()->where('receipt_kind', 'normal')->sole();
        $this->excess = $this->receipt->lines()->where('receipt_kind', 'gift')->sole();
    }

    public function test_document_numbers_use_taipei_time_and_advance_on_same_second_collisions(): void
    {
        $this->travelTo(now()->setDate(2030, 1, 2)->setTime(15, 4, 9));

        foreach (['09', '10'] as $second) {
            $order = app(OrderWorkflow::class)->saveDraft($this->buyer, 'purchase', $this->order->supplier_id, self::DATE, [
                ['product_id' => $this->normal->product_id, 'quantity' => '1', 'unit_price' => '10'],
            ]);
            $receipt = $this->inventory->saveDraft($this->warehouse, 'receipt', self::DATE, [
                ['order_line_id' => $order->lines->sole()->id, 'quantity' => '1'],
            ], $order);
            $this->inventory->confirmReceipt($this->warehouse, $receipt);
            $acceptance = $this->inventory->acceptPurchase($this->buyer, $order, [$this->select($receipt->lines()->sole(), 'normal')]);

            $timestamp = '203001021504'.$second;
            $this->assertSame('PO-'.$timestamp, $order->fresh()->number);
            $this->assertSame('GR-'.$timestamp, $receipt->fresh()->number);
            $this->assertSame('AC-'.$timestamp, $acceptance->fresh()->number);
        }
    }

    public function test_gift_receipts_preserve_the_original_purchase_amount_and_reverse_cleanly(): void
    {
        $gift = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'gift'),
        ]);
        $entry = $gift->lines()->where('handling', 'gift')->sole();
        $this->assertSame('0.0000', $entry->unit_price);
        $this->assertSame('0', $entry->amount);
        $this->assertSame('fulfilled', $this->order->fresh()->status);
        $this->assertSame('10000', $this->order->fresh()->total_amount);
        $this->assertSame('100.000', $this->order->lines()->sole()->processed_quantity);
        $this->assertSame('110.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->actingAs($this->buyer);
        Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->assertSee('贈品入庫')->assertSee('10.000');

        $this->inventory->reverseAcceptance($this->account('manager'), $gift, '贈品倉別錯誤');
        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->assertSame('pending', $this->normal->fresh()->processing_status);
        $this->assertSame('pending', $this->excess->fresh()->processing_status);
        $this->assertSame('0.000', $this->normal->product->stockBalance()->sole()->quantity);
        Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->assertSee('尚無贈品入庫');

        $newAcceptance = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'gift'),
        ]);
        $this->assertNotSame($gift->id, $newAcceptance->id);
        $this->assertSame('110.000', $this->normal->product->stockBalance()->sole()->quantity);
    }

    public function test_increasing_purchase_quantity_uses_original_price_records_the_change_and_reverses_it(): void
    {
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'increase'),
        ]);

        $extra = $acceptance->lines()->where('receipt_line_id', $this->excess->id)->sole();
        $this->assertSame('100.0000', $extra->unit_price);
        $this->assertSame('1000', $extra->amount);
        $this->assertSame('11000', $this->order->fresh()->total_amount);
        $this->assertSame('110.000', $this->order->lines()->sole()->quantity);
        $this->assertSame('110.000', $this->order->lines()->sole()->processed_quantity);
        $this->assertSame('fulfilled', $this->order->fresh()->status);
        $audit = AuditLog::where('action', 'order.quantities_increased')->sole();
        $this->assertSame($this->buyer->id, $audit->user_id);
        $this->assertSame($acceptance->id, $audit->data['acceptance_id']);

        $this->inventory->reverseAcceptance($this->account('manager'), $acceptance, '發票數量有誤');
        $this->assertSame('10000', $this->order->fresh()->total_amount);
        $this->assertSame('100.000', $this->order->lines()->sole()->quantity);
        $this->assertSame('0.000', $this->order->lines()->sole()->processed_quantity);
        $this->assertSame('0.000', $this->normal->product->stockBalance()->sole()->quantity);
    }

    public function test_supplement_is_created_and_accepted_atomically_without_another_receipt(): void
    {
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'defer'),
        ]);
        $supplement = $this->order->supplements()->sole();
        $child = ReceiptAcceptance::where('order_id', $supplement->id)->sole();
        $marker = $acceptance->lines()->where('handling', 'defer')->sole();
        $this->assertSame($supplement->id, $marker->supplement_order_id);
        $this->assertSame($child->id, $marker->supplement_acceptance_id);
        $this->assertNull($marker->warehouse_id);
        $this->assertSame('0', $marker->amount);
        $this->assertSame('10000', $this->order->fresh()->total_amount);
        $this->assertSame('1000', $supplement->total_amount);
        $this->assertSame('fulfilled', $supplement->status);
        $this->assertSame('fulfilled', $this->order->fresh()->status);
        $this->assertSame($this->order->supplier_id, $supplement->supplier_id);
        $this->assertSame($supplement->lines()->sole()->id, $this->excess->fresh()->supplement_order_line_id);
        $this->assertSame('100.0000', $child->lines()->sole()->unit_price);
        $this->assertSame($this->excess->id, $child->lines()->sole()->receipt_line_id);
        $this->assertSame('processed', $this->excess->fresh()->processing_status);
        $this->assertSame('110.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertDatabaseCount('inventory_documents', 1);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseCount('receipt_acceptance_lines', 3);
    }

    public function test_supplement_acceptance_can_reverse_and_reaccept_independently(): void
    {
        $parent = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'defer'),
        ]);
        $supplement = $this->order->supplements()->sole();
        $child = ReceiptAcceptance::where('order_id', $supplement->id)->sole();
        $this->inventory->reverseAcceptance($this->account('manager'), $child, '補單倉別錯誤');
        $this->assertNull($parent->fresh()->reversed_at);
        $this->assertSame('confirmed', $supplement->fresh()->status);
        $this->assertSame('fulfilled', $this->order->fresh()->status);
        $this->assertSame('100.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertSame('pending', $this->excess->fresh()->processing_status);
        $this->assertSame($supplement->lines()->sole()->id, $this->excess->fresh()->supplement_order_line_id);
        $this->assertSame([$this->receipt->id], array_column($this->inventory->previewPurchaseAcceptance($this->buyer, $supplement)['receipts'], 'id'));

        $reaccepted = $this->inventory->acceptPurchase($this->buyer, $supplement, [$this->select($this->excess, 'supplement')]);
        $this->assertNotSame($child->id, $reaccepted->id);
        $this->assertSame('fulfilled', $supplement->fresh()->status);
        $this->assertSame('110.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_original_acceptance_reversal_does_not_reverse_the_supplement(): void
    {
        $parent = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'defer'),
        ]);
        $supplement = $this->order->supplements()->sole();
        $child = ReceiptAcceptance::where('order_id', $supplement->id)->sole();
        $this->inventory->reverseAcceptance($this->account('manager'), $parent, '原單倉別錯誤');
        $this->assertNull($child->fresh()->reversed_at);
        $this->assertSame('fulfilled', $supplement->fresh()->status);
        $this->assertSame('processed', $this->excess->fresh()->processing_status);
        $this->assertSame('pending', $this->normal->fresh()->processing_status);
        $this->assertSame('10.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->inventory->acceptPurchase($this->buyer, $this->order, [$this->select($this->normal, 'normal')]);
        $this->assertSame('110.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_returned_excess_is_recorded_without_stock_or_fulfillment_and_can_be_reversed(): void
    {
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), ['receipt_line_id' => $this->excess->id, 'handling' => 'return'],
        ]);
        $entry = $acceptance->lines()->where('handling', 'return')->sole();
        $this->assertNull($entry->warehouse_id);
        $this->assertSame('0', $entry->amount);
        $this->assertSame('100.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertSame('100.000', $this->order->lines()->sole()->processed_quantity);
        $this->assertSame('processed', $this->excess->fresh()->processing_status);
        $this->assertSame('posted', $this->receipt->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->inventory->reverseAcceptance($this->account('manager'), $acceptance, '取消退料');
        $this->assertSame('pending', $this->excess->fresh()->processing_status);
        $this->assertSame('0.000', $this->normal->product->stockBalance()->sole()->quantity);
    }

    public function test_all_return_and_all_supplement_receipts_can_complete_without_processing_other_receipts(): void
    {
        $returned = $this->specialReceipt('3');
        $returnLine = $returned->lines()->sole();
        $acceptance = $this->inventory->acceptPurchase($this->buyer, $this->order, [
            ['receipt_line_id' => $returnLine->id, 'handling' => 'return'],
        ]);
        $this->assertSame('processed', $returnLine->fresh()->processing_status);
        $this->assertSame('posted', $returned->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('pending', $this->normal->fresh()->processing_status);
        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->inventory->reverseAcceptance($this->account('manager'), $acceptance, '取消整單退料');
        $this->assertSame('pending', $returnLine->fresh()->processing_status);

        $supplemented = $this->specialReceipt('4');
        $this->inventory->acceptPurchase($this->buyer, $this->order, [$this->select($supplemented->lines()->sole(), 'defer')]);
        $this->assertSame('posted', $supplemented->fresh()->status);
        $this->assertSame('4.000', $this->normal->product->stockBalance()->sole()->quantity);
        $this->assertSame('pending', $this->normal->fresh()->processing_status);
        $this->assertSame('pending', $this->excess->fresh()->processing_status);
        $this->assertSame('confirmed', $this->order->fresh()->status);
    }

    public function test_invalid_supplement_warehouse_rolls_back_every_generated_document(): void
    {
        try {
            $this->inventory->acceptPurchase($this->buyer, $this->order, [
                $this->select($this->normal, 'normal'), ['receipt_line_id' => $this->excess->id, 'handling' => 'defer', 'warehouse_id' => 999999],
            ]);
            $this->fail('Supplement warehouse must be validated atomically.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('receipt_acceptances', 0);
            $this->assertDatabaseCount('inventory_movements', 0);
            $this->assertNull($this->excess->fresh()->supplement_order_line_id);
            $this->assertSame('pending', $this->normal->fresh()->processing_status);
        }
    }

    public function test_supplement_reversal_cannot_make_stock_negative(): void
    {
        $this->inventory->acceptPurchase($this->buyer, $this->order, [
            $this->select($this->normal, 'normal'), $this->select($this->excess, 'defer'),
        ]);
        $supplement = $this->order->supplements()->sole();
        $child = ReceiptAcceptance::where('order_id', $supplement->id)->sole();
        $manager = $this->account('manager');
        $adjustment = $this->inventory->saveDraft($manager, 'adjustment', self::DATE, [
            ['product_id' => $this->normal->product_id, 'quantity' => '-105'],
        ], reason: '測試已消耗庫存');
        $this->inventory->post($manager, $adjustment);
        try {
            $this->inventory->reverseAcceptance($manager, $child, '庫存不足無法沖銷');
            $this->fail('Insufficient stock must block supplement reversal.');
        } catch (ValidationException) {
            $this->assertNull($child->fresh()->reversed_at);
            $this->assertSame('fulfilled', $supplement->fresh()->status);
            $this->assertSame('processed', $this->excess->fresh()->processing_status);
            $this->assertSame('5.000', $this->normal->product->stockBalance()->sole()->quantity);
        }
    }

    private function specialReceipt(string $quantity): InventoryDocument
    {
        $receipt = $this->inventory->saveDraft($this->warehouse, 'receipt', self::DATE, [
            ['order_line_id' => $this->normal->order_line_id, 'quantity' => $quantity, 'suggested_handling' => 'gift'],
        ], $this->order);

        return $this->inventory->confirmReceipt($this->warehouse, $receipt);
    }

    public function test_invalid_lines_and_duplicate_submissions_cannot_post_stock_twice(): void
    {
        $other = app(OrderWorkflow::class)->saveDraft($this->buyer, 'purchase', $this->order->supplier_id, self::DATE, [
            ['product_id' => $this->normal->product_id, 'quantity' => '20', 'unit_price' => '25'],
        ]);
        $normal = $this->select($this->normal, 'normal');
        $gift = $this->select($this->excess, 'gift');
        foreach ([
            [$this->order, []], [$this->order, [$normal, $normal]], [$other, [$normal]],
            [$this->order, [$normal]],
            [$this->order, [$this->select($this->normal, 'return'), $gift]],
            [$this->order, [$normal, $this->select($this->excess, 'normal')]],
            [$this->order, [$normal, array_replace($gift, ['warehouse_id' => null])]],
        ] as [$order, $selection]) {
            try {
                $this->inventory->acceptPurchase($this->buyer, $order, $selection);
                $this->fail('Invalid acceptance should have been rejected.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('inventory_movements', 0);
                $this->assertDatabaseCount('receipt_acceptances', 0);
                $this->assertSame('pending', $this->normal->fresh()->processing_status);
            }
        }

        $this->inventory->acceptPurchase($this->buyer, $this->order, [$normal, $gift]);
        try {
            $this->inventory->acceptPurchase($this->buyer, $this->order, [$normal, $gift]);
            $this->fail('Processed lines cannot be accepted again.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('inventory_movements', 2);
            $this->assertSame('processed', $this->excess->fresh()->processing_status);
        }
    }

    private function select(InventoryDocumentLine $line, string $handling): array
    {
        return ['receipt_line_id' => $line->id, 'handling' => $handling, 'warehouse_id' => Warehouse::defaultId()];
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('key', $role)->sole());

        return $user;
    }
}
