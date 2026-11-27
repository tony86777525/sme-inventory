<?php

namespace Tests\Feature;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\InventoryDocuments\Pages\CreateInventoryDocument;
use App\Filament\Resources\InventoryDocuments\Pages\ViewInventoryDocument;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\ReceiptAcceptances\Pages\ListReceiptAcceptances;
use App\Filament\Resources\ReceiptAcceptances\Pages\ViewReceiptAcceptance;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Widgets\WorkOverview;
use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentWorkflowPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_order_pages_support_partial_receipt_and_shipment_with_price_permissions(): void
    {
        $purchaser = $this->account('purchasing');
        $sales = $this->account('sales');
        $warehouse = $this->account('warehouse');
        $supplier = Supplier::create(['name' => '測試供應商']);
        $customer = Customer::create(['name' => '測試客戶']);
        $product = Product::create(['sku' => 'PANEL-100', 'name' => '測試品項', 'unit' => '件']);

        $this->actingAs($purchaser);
        $purchase = $this->confirmOrder('purchase', $supplier->id, $product);

        Livewire::test(ListReceiptAcceptances::class)->assertActionHidden('createAcceptance');
        $this->actingAs($warehouse);
        $receipt = $this->postFromOrder('receipt', $purchase, '7.000', $sales);
        $this->actingAs($warehouse);

        $this->assertSame('7.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('3.000', $purchase->lines()->firstOrFail()->remaining_quantity);
        $this->get(OrderResource::getUrl('view', ['record' => $purchase]))
            ->assertOk()
            ->assertSee('部分履約')
            ->assertSee($receipt->number)
            ->assertSee('3.000')
            ->assertDontSee('未稅單價')
            ->assertDontSee('9876.5432');
        $this->get(InventoryDocumentResource::getUrl('view', ['record' => $receipt]))
            ->assertOk()
            ->assertSee($purchase->number)
            ->assertDontSee('9876.5432');
        $this->get(OrderResource::getUrl('create'))->assertForbidden();

        $this->actingAs($sales);
        $sale = $this->confirmOrder('sales', $customer->id, $product);
        $this->get(OrderResource::getUrl('view', ['record' => $purchase]))->assertNotFound();
        $this->get(InventoryDocumentResource::getUrl('view', ['record' => $receipt]))->assertNotFound();
        $this->get(OrderResource::getUrl('view', ['record' => $sale]))
            ->assertOk()
            ->assertSee('9876.5432');
        $this->get(OrderResource::getUrl('edit', ['record' => $sale]))->assertForbidden();

        $this->actingAs($warehouse);
        $shipment = $this->postFromOrder('shipment', $sale, '4.000');

        $this->assertSame('3.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('6.000', $sale->lines()->firstOrFail()->remaining_quantity);
        $this->get(OrderResource::getUrl('view', ['record' => $sale]))
            ->assertOk()
            ->assertSee($shipment->number)
            ->assertDontSee('9876.5432');
    }

    public function test_order_party_search_checks_the_role_for_the_current_type(): void
    {
        $supplier = Supplier::create(['name' => 'Sealed Supplier']);
        Customer::create(['name' => 'Sealed Customer']);
        $this->actingAs($this->account('purchasing'));

        Livewire::withQueryParams(['type' => 'purchase'])->test(CreateOrder::class)
            ->call('callSchemaComponentMethod', 'form.party_id', 'getSearchResultsForJs', ['Sealed'])
            ->assertReturned([['label' => $supplier->name, 'value' => (string) $supplier->id, 'isDisabled' => false]])
            ->set('data.type', 'sales')
            ->call('callSchemaComponentMethod', 'form.party_id', 'getSearchResultsForJs', ['Sealed'])
            ->assertReturned([]);
    }

    public function test_closed_purchase_order_receipts_can_be_returned_and_voided_through_the_panel(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $manager = $this->account('manager');
        $supplier = Supplier::create(['name' => '測試供應商']);
        $product = Product::create(['sku' => 'CLOSE-1', 'name' => '測試商品', 'unit' => '盒']);
        $orders = app(OrderWorkflow::class);
        $inventory = app(InventoryWorkflow::class);
        $order = $orders->saveDraft($buyer, 'purchase', $supplier->id, '2026-11-26', [
            ['product_id' => $product->id, 'quantity' => '20', 'unit_price' => '5'],
        ]);
        $order = $orders->confirm($buyer, $order);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', '2026-11-26', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '8'],
        ], $order);
        $second = $inventory->saveDraft($warehouse, 'receipt', '2026-11-26', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '1'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);
        $inventory->confirmReceipt($warehouse, $second);
        $sales = $this->account('sales');
        $acceptance = $inventory->createAcceptance($sales, $receipt);
        $orders->close($manager, $order, '取消剩餘採購');

        $this->actingAs($sales);
        $receiptUrl = ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]);
        Livewire::test(ViewReceiptAcceptance::class, ['record' => $acceptance->id])
            ->callAction('accept')
            ->assertNotified('無法完成作業')
            ->assertRedirect($receiptUrl);
        $this->actingAs($warehouse);
        Livewire::test(ViewInventoryDocument::class, ['record' => $receipt->id])
            ->assertSee('草稿')
            ->assertActionHidden('post');
        $this->assertSame('draft', $receipt->fresh()->status);

        foreach ([$receipt, $second] as $document) {
            Livewire::test(ViewInventoryDocument::class, ['record' => $document->id])
                ->callAction('void', data: ['reason' => '訂單已結清'])
                ->assertHasNoActionErrors();
            $this->get(InventoryDocumentResource::getUrl('view', ['record' => $document]))
                ->assertOk()->assertSee('已作廢');
            $this->assertSame('void', $document->fresh()->status);
        }
    }

    public function test_order_quantity_is_validated_before_it_can_be_rounded(): void
    {
        $supplier = Supplier::create(['name' => '測試供應商']);
        $product = Product::create(['sku' => 'DECIMAL-100', 'name' => '測試品項', 'unit' => '件']);
        $this->actingAs($this->account('purchasing'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'party_id' => $supplier->id,
                'order_date' => '2026-11-25',
                'lines' => [['product_id' => $product->id, 'quantity' => '123456789123.0001', 'unit_price' => '1']],
            ])
            ->call('create')
            ->assertHasFormErrors();

        $this->assertDatabaseCount('orders', 0);
    }

    private function confirmOrder(string $type, int $party, Product $product): Order
    {
        Livewire::withQueryParams(['type' => $type])->test(CreateOrder::class)
            ->fillForm([
                'party_id' => $party,
                'order_date' => '2026-11-25',
                'lines' => [['product_id' => $product->id, 'quantity' => '10.000', 'unit_price' => '9876.5432']],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $order = Order::query()->where('type', $type)->sole();
        $this->assertSame('draft', $order->status);
        $this->assertSame('9876.5432', $order->lines()->firstOrFail()->unit_price);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('confirm')
            ->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));

        $this->assertSame('confirmed', $order->refresh()->status);

        return $order;
    }

    private function postFromOrder(string $type, Order $order, string $quantity, ?User $sales = null): InventoryDocument
    {
        $orderLine = $order->lines()->sole();

        Livewire::withQueryParams(['type' => $type, 'order' => $order->id])->test(CreateInventoryDocument::class)
            ->assertFormSet([
                'type' => $type,
                'order_id' => $order->id,
                'lines' => [['order_line_id' => $orderLine->id, 'quantity' => '10.000']],
            ])
            ->fillForm([
                'document_date' => '2026-11-26',
                'lines' => [['order_line_id' => $orderLine->id, 'quantity' => $quantity]],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $document = $order->inventoryDocuments()->sole();
        $this->assertSame('draft', $document->status);
        $this->assertSame($quantity, $document->lines()->sole()->quantity);

        if ($sales) {
            Livewire::test(ViewInventoryDocument::class, ['record' => $document->getRouteKey()])
                ->assertActionHidden('post')
                ->callAction('confirmReceipt')
                ->assertRedirect(InventoryDocumentResource::getUrl('view', ['record' => $document]));
            $this->assertSame(InventoryDocument::PENDING_POST, $document->refresh()->status);
            Livewire::test(ViewInventoryDocument::class, ['record' => $document->getRouteKey()])
                ->assertActionHidden('post')
                ->assertActionHidden('edit')
                ->assertActionDoesNotExist('createAcceptance');
            $this->actingAs($sales);
            Livewire::withoutLazyLoading()->test(WorkOverview::class)
                ->assertSee('待過帳收料單');
            Livewire::test(ListReceiptAcceptances::class)
                ->assertActionVisible('createAcceptance')
                ->callAction('createAcceptance', data: ['receipt_id' => $document->id])
                ->assertRedirect();
            $acceptance = $document->acceptance()->sole();
            Livewire::test(ViewReceiptAcceptance::class, ['record' => $acceptance->id])
                ->assertSee('入庫前未交量')
                ->assertSee('本次實收量')
                ->assertSee('7.000')
                ->callAction('accept')
                ->assertRedirect();
            $this->assertNotNull($acceptance->fresh()->accepted_at);

            return $document->refresh();
        }

        Livewire::test(ViewInventoryDocument::class, ['record' => $document->getRouteKey()])
            ->callAction('post')
            ->assertRedirect(InventoryDocumentResource::getUrl('view', ['record' => $document]));

        $this->assertSame('posted', $document->refresh()->status);

        return $document;
    }

    private function account(string $key): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['key' => $key], ['name' => Role::LABELS[$key]]));

        return $user;
    }
}
