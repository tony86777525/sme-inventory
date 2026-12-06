<?php

namespace Tests\Feature;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\InventoryDocuments\Pages\CreateInventoryDocument;
use App\Filament\Resources\InventoryDocuments\Pages\EditInventoryDocument;
use App\Filament\Resources\InventoryDocuments\Pages\ListInventoryDocuments;
use App\Filament\Resources\InventoryDocuments\Pages\ViewInventoryDocument;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\ReceiptAcceptances\Pages\ListReceiptAcceptances;
use App\Filament\Resources\ReceiptAcceptances\Pages\ReviewReceiptAcceptance;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Widgets\WorkOverview;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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

    public function test_purchase_pages_support_partial_receipt_with_price_permissions(): void
    {
        $purchaser = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $supplier = Supplier::create(['name' => '測試供應商']);
        $product = Product::create(['sku' => 'PANEL-100', 'name' => '測試品項', 'unit' => '件']);

        $this->actingAs($purchaser);
        $purchase = $this->confirmOrder('purchase', $supplier->id, $product);

        $this->actingAs($warehouse);
        Livewire::test(CreateInventoryDocument::class)
            ->assertFormSet(['type' => 'receipt'])
            ->assertFormFieldExists('type', fn (Select $field): bool => $field->getOptions() === InventoryDocumentResource::TYPES
                && $field->getEnabledOptions() === ['receipt' => '收料單']);
        $receipt = $this->postFromOrder('receipt', $purchase, '7.000', $purchaser);
        $this->actingAs($warehouse);

        $this->assertSame('10.000', $product->stockBalance()->firstOrFail()->quantity);
        $this->assertSame('0.000', $purchase->lines()->firstOrFail()->remaining_quantity);
        $this->get(OrderResource::getUrl('view', ['record' => $purchase]))
            ->assertOk()
            ->assertSee('已履約')
            ->assertSee($receipt->number)
            ->assertSee('0.000')
            ->assertDontSee('未稅單價')
            ->assertDontSee('9876.5432');
        $this->get(InventoryDocumentResource::getUrl('view', ['record' => $receipt]))
            ->assertOk()
            ->assertSee($purchase->number)
            ->assertDontSee('9876.5432');
        $this->get(OrderResource::getUrl('create'))->assertForbidden();

    }

    public function test_manager_can_open_stock_forms_with_the_corresponding_type_selected(): void
    {
        $this->actingAs($this->account('manager'));

        foreach (['createOpening' => 'opening', 'createAdjustment' => 'adjustment'] as $action => $type) {
            Livewire::test(ListInventoryDocuments::class)
                ->assertActionVisible($action)
                ->assertActionHasUrl($action, InventoryDocumentResource::getUrl('create', ['type' => $type]));
            Livewire::withQueryParams(['type' => $type])->test(CreateInventoryDocument::class)
                ->assertFormSet(['type' => $type])
                ->assertFormFieldExists('type', fn (Select $field): bool => array_keys($field->getEnabledOptions()) === [$type]);
        }
    }

    public function test_order_party_search_checks_the_role_for_the_current_type(): void
    {
        $supplier = Supplier::create(['name' => 'Sealed Supplier']);
        $this->actingAs($this->account('purchasing'));

        Livewire::withQueryParams(['type' => 'purchase'])->test(CreateOrder::class)
            ->call('callSchemaComponentMethod', 'form.party_id', 'getOptionsForJs')
            ->assertReturned([['label' => $supplier->name, 'value' => (string) $supplier->id, 'isDisabled' => false]])
            ->call('callSchemaComponentMethod', 'form.party_id', 'getSearchResultsForJs', ['Sealed'])
            ->assertReturned([['label' => $supplier->name, 'value' => (string) $supplier->id, 'isDisabled' => false]])
            ->set('data.type', 'sales')
            ->call('callSchemaComponentMethod', 'form.party_id', 'getOptionsForJs')
            ->assertReturned([])
            ->call('callSchemaComponentMethod', 'form.party_id', 'getSearchResultsForJs', ['Sealed'])
            ->assertReturned([]);
    }

    public function test_source_orders_are_preloaded_searchable_and_filtered_by_type_and_permission(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $supplier = Supplier::create(['name' => '預載供應商']);
        $product = Product::create(['sku' => 'PRELOAD', 'name' => '預載子件', 'unit' => '件']);
        $workflow = app(OrderWorkflow::class);
        $lines = [['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '5']];
        $purchases = collect(range(1, 31))->map(fn () => $workflow->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-01', $lines));
        $excluded = $workflow->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-02', $lines);
        $excluded->update(['supplement_of_id' => $purchases->first()->id]);
        $fulfilled = $workflow->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-02', $lines);
        $fulfilled->update(['status' => 'fulfilled']);

        $options = $purchases->reverse()->take(30)->map(fn (Order $order): array => [
            'label' => "{$order->number} {$order->party_name}", 'value' => (string) $order->id, 'isDisabled' => false,
        ])->values()->all();
        $oldest = $purchases->first();
        $this->actingAs($warehouse);
        $this->assertNull(InventoryDocumentResource::findSourceOrder('receipt', $fulfilled->id));
        Livewire::withQueryParams(['type' => 'receipt', 'order' => $fulfilled->id])->test(CreateInventoryDocument::class)
            ->assertFormSet(['order_id' => null, 'lines' => []]);
        Livewire::withQueryParams(['type' => 'receipt'])->test(CreateInventoryDocument::class)
            ->assertFormSet(['order_id' => null])
            ->call('callSchemaComponentMethod', 'form.order_id', 'getOptionsForJs')
            ->assertReturned($options)
            ->call('callSchemaComponentMethod', 'form.order_id', 'getSearchResultsForJs', [$oldest->number])
            ->assertReturned([['label' => "{$oldest->number} {$oldest->party_name}", 'value' => (string) $oldest->id, 'isDisabled' => false]])
            ->call('callSchemaComponentMethod', 'form.order_id', 'getSearchResultsForJs', [$supplier->name])
            ->assertReturned($options)
            ->call('callSchemaComponentMethod', 'form.order_id', 'getSearchResultsForJs', [$fulfilled->number])
            ->assertReturned([])
            ->fillForm(['order_id' => $oldest->id])
            ->assertFormSet(['lines' => [['order_line_id' => $oldest->lines->sole()->id, 'quantity' => '10.000', 'suggested_handling' => 'normal']]]);

        $this->actingAs($this->account('manager'));
        Livewire::withQueryParams(['type' => 'opening'])->test(CreateInventoryDocument::class)
            ->set('data.type', 'receipt')
            ->call('callSchemaComponentMethod', 'form.order_id', 'getOptionsForJs')
            ->assertReturned([])
            ->call('callSchemaComponentMethod', 'form.order_id', 'getSearchResultsForJs', [$supplier->name])
            ->assertReturned([]);
    }

    public function test_receipt_line_options_and_handling_survive_creation_editing_and_acceptance_review(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $supplier = Supplier::create(['name' => '供應商']);
        $product = Product::create(['sku' => 'LINE', 'name' => '訂單內子件', 'unit' => '件']);
        Product::create(['sku' => 'OUTSIDE', 'name' => '訂單外子件', 'unit' => '件']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-01', [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '5'],
        ]);
        $source = $order->lines->sole();
        $this->actingAs($warehouse);
        $create = Livewire::withQueryParams(['type' => 'receipt', 'order' => $order->id])->test(CreateInventoryDocument::class);
        $key = array_key_first($create->get('data.lines'));
        $options = [['label' => 'LINE 訂單內子件 · 剩餘應交 100.000 件', 'value' => (string) $source->id, 'isDisabled' => false]];
        $create->call('callSchemaComponentMethod', "form.lines.{$key}.order_line_id", 'getOptionsForJs')
            ->assertReturned($options)
            ->call('callSchemaComponentMethod', "form.lines.{$key}.order_line_id", 'getSearchResultsForJs', ['訂單內'])
            ->assertReturned($options)
            ->call('callSchemaComponentMethod', "form.lines.{$key}.order_line_id", 'getSearchResultsForJs', ['OUTSIDE'])
            ->assertReturned([])
            ->fillForm(['lines' => [['order_line_id' => $source->id, 'quantity' => '101', 'suggested_handling' => 'normal']]])
            ->call('create')->assertHasFormErrors();
        $this->assertDatabaseCount('inventory_documents', 0);
        $create->fillForm(['lines' => [
            ['order_line_id' => $source->id, 'quantity' => '100', 'suggested_handling' => 'normal'],
            ['order_line_id' => $source->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
        ]])->call('create')->assertHasNoFormErrors()->assertRedirect();
        $receipt = $order->inventoryDocuments()->sole();
        $edit = Livewire::test(EditInventoryDocument::class, ['record' => $receipt->id]);
        $rows = array_values($edit->get('data.lines'));
        $this->assertSame(['normal', 'gift'], array_column($rows, 'suggested_handling'));
        $key = array_key_first($edit->get('data.lines'));
        $edit->call('callSchemaComponentMethod', "form.lines.{$key}.order_line_id", 'getOptionsForJs')
            ->assertReturned($options)
            ->fillForm(['lines' => [
                ['order_line_id' => $source->id, 'quantity' => '100', 'suggested_handling' => 'normal'],
                ['order_line_id' => $source->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
            ]])->call('save')->assertHasNoFormErrors();
        $this->assertSame('gift', $receipt->lines()->reorder('id', 'desc')->first()->suggested_handling);
        app(InventoryWorkflow::class)->confirmReceipt($warehouse, $receipt);
        $special = $receipt->lines()->where('receipt_kind', 'gift')->sole();
        $normal = $receipt->lines()->where('receipt_kind', 'normal')->sole();
        $this->actingAs($buyer);
        Livewire::test(ReviewReceiptAcceptance::class, ['order' => $order->id])
            ->assertDontSee('type="checkbox"', escape: false)
            ->assertSet('selectedReceiptIds', [])
            ->assertSet("selection.{$special->id}.handling", 'gift')
            ->set('selectedReceiptIds', [$receipt->id])
            ->assertActionDisabled('accept')
            ->set("selection.{$normal->id}.warehouse_id", Warehouse::defaultId())
            ->set("selection.{$special->id}.handling", 'gift')
            ->set("selection.{$special->id}.warehouse_id", Warehouse::defaultId())
            ->callAction('accept')->assertRedirect();
        $this->assertSame('gift', ReceiptAcceptance::query()->sole()->lines()->where('receipt_line_id', $special->id)->sole()->handling);
        $this->assertSame('gift', $special->fresh()->suggested_handling);
        $this->assertSame(2, ReceiptAcceptance::query()->sole()->lines()->count());
        $this->assertSame('posted', $receipt->fresh()->status);
    }

    public function test_acceptance_selects_multiple_receipts_and_all_return_needs_no_warehouse(): void
    {
        $buyer = $this->account('purchasing');
        $receiver = $this->account('warehouse');
        $supplier = Supplier::create(['name' => '合併驗收供應商']);
        $product = Product::create(['sku' => 'BATCH', 'name' => '分批子件', 'unit' => '件']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-01', [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '5'],
        ]);
        $workflow = app(InventoryWorkflow::class);
        $receipts = [];
        foreach (['normal', 'normal', 'gift'] as $handling) {
            $receipts[] = $workflow->confirmReceipt($receiver, $workflow->saveDraft($receiver, 'receipt', '2026-12-01', [
                ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '10', 'suggested_handling' => $handling],
            ], $order));
        }

        $this->actingAs($buyer);
        $page = Livewire::test(ReviewReceiptAcceptance::class, ['order' => $order->id])
            ->assertSet('selectedReceiptIds', [])
            ->assertActionDisabled('accept')
            ->set('selectedReceiptIds', [$receipts[0]->id, $receipts[1]->id]);
        foreach (array_slice($receipts, 0, 2) as $receipt) {
            $page->set('selection.'.$receipt->lines()->sole()->id.'.warehouse_id', Warehouse::defaultId());
        }
        $page->callAction('accept')->assertRedirect();
        $this->assertSame(2, ReceiptAcceptance::query()->sole()->lines()->count());
        $this->assertSame('pending', $receipts[2]->lines()->sole()->processing_status);
        $this->assertSame('20.000', $product->stockBalance()->sole()->quantity);

        Livewire::test(ReviewReceiptAcceptance::class, ['order' => $order->id])
            ->set('selectedReceiptIds', [$receipts[2]->id])
            ->assertActionDisabled('accept')
            ->set('selection.'.$receipts[2]->lines()->sole()->id.'.handling', 'return')
            ->assertActionEnabled('accept')
            ->callAction('accept')->assertRedirect();
        $this->assertSame('processed', $receipts[2]->lines()->sole()->processing_status);
        $this->assertSame('20.000', $product->stockBalance()->sole()->quantity);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_source_order_options_are_empty_when_no_orders_exist(): void
    {
        $this->actingAs($this->account('warehouse'));
        Livewire::test(CreateInventoryDocument::class)
            ->call('callSchemaComponentMethod', 'form.order_id', 'getOptionsForJs')
            ->assertReturned([]);
    }

    public function test_new_purchase_can_be_received_immediately_without_manual_confirmation_or_closure(): void
    {
        $buyer = $this->account('purchasing');
        $supplier = Supplier::create(['name' => '測試供應商']);
        $product = Product::create(['sku' => 'READY', 'name' => '測試子件', 'unit' => '盒']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, '2026-11-26', [
            ['product_id' => $product->id, 'quantity' => '20', 'unit_price' => '5'],
        ]);

        $this->actingAs($buyer);
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertSee('待履約')
            ->assertActionDoesNotExist('confirm')
            ->assertActionDoesNotExist('close');
        $this->actingAs($this->account('warehouse'));
        Livewire::withQueryParams(['type' => 'receipt', 'order' => $order->id])->test(CreateInventoryDocument::class)
            ->assertFormSet(['order_id' => $order->id])
            ->assertFormFieldIsHidden('warehouse_id');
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
        $this->assertSame('9876.5432', $order->lines()->firstOrFail()->unit_price);

        $this->assertSame('confirmed', $order->refresh()->status);

        return $order;
    }

    private function postFromOrder(string $type, Order $order, string $quantity, ?User $purchaser = null): InventoryDocument
    {
        $orderLine = $order->lines()->sole();

        Livewire::withQueryParams(['type' => $type, 'order' => $order->id])->test(CreateInventoryDocument::class)
            ->assertFormSet([
                'type' => $type,
                'order_id' => $order->id,
                'lines' => [['order_line_id' => $orderLine->id, 'quantity' => '10.000', ...($type === 'receipt' ? ['suggested_handling' => 'normal'] : [])]],
            ])
            ->fillForm([
                'document_date' => '2026-11-26',
                'lines' => [['order_line_id' => $orderLine->id, 'quantity' => $quantity, ...($type === 'receipt' ? ['suggested_handling' => 'normal'] : [])]],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $document = $order->inventoryDocuments()->sole();
        $this->assertSame('draft', $document->status);
        $this->assertSame($quantity, $document->lines()->sole()->quantity);

        if ($purchaser) {
            Livewire::test(ViewInventoryDocument::class, ['record' => $document->getRouteKey()])
                ->assertActionHidden('post')
                ->callAction('confirmReceipt')
                ->assertRedirect(InventoryDocumentResource::getUrl('view', ['record' => $document]));
            $this->assertSame(InventoryDocument::PENDING_POST, $document->refresh()->status);
            Livewire::test(ViewInventoryDocument::class, ['record' => $document->getRouteKey()])
                ->assertActionHidden('post')
                ->assertActionHidden('edit')
                ->assertActionDoesNotExist('createAcceptance');
            $this->actingAs($purchaser);
            Livewire::withoutLazyLoading()->test(WorkOverview::class)
                ->assertSee('待驗收採購單');
            $reviewUrl = ReceiptAcceptanceResource::getUrl('review', ['order' => $order->id]);
            Livewire::test(ListReceiptAcceptances::class)
                ->assertActionVisible('createAcceptance')
                ->callAction('createAcceptance', data: ['order_id' => $order->id])
                ->assertRedirect($reviewUrl);
            $lineId = $document->lines()->sole()->id;
            Livewire::test(ReviewReceiptAcceptance::class, ['order' => $order->id])
                ->set('selectedReceiptIds', [$document->id])
                ->assertSee($document->number)
                ->set("selection.{$lineId}.warehouse_id", Warehouse::defaultId())
                ->callAction('accept')
                ->assertRedirect();
            $this->assertSame('3.000', $orderLine->fresh()->remaining_quantity);
            $this->assertSame('7.000', $orderLine->product->stockBalance()->sole()->quantity);
            $acceptance = ReceiptAcceptance::query()->sole();
            $this->get(ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]))
                ->assertOk()->assertSee($document->number);

            $inventory = app(InventoryWorkflow::class);
            $warehouse = User::findOrFail($document->created_by);
            $lastBatch = $inventory->saveDraft($warehouse, 'receipt', '2026-11-26', [
                ['order_line_id' => $orderLine->id, 'quantity' => '3.000'],
            ], $order);
            $inventory->confirmReceipt($warehouse, $lastBatch);
            $lastLineId = $lastBatch->lines()->sole()->id;
            Livewire::test(ReviewReceiptAcceptance::class, ['order' => $order->id])
                ->set('selectedReceiptIds', [$lastBatch->id])
                ->assertSee($lastBatch->number)
                ->set("selection.{$lastLineId}.warehouse_id", Warehouse::defaultId())
                ->callAction('accept')->assertRedirect();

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
