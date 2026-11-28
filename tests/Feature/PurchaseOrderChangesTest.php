<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\AuditLog;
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
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseOrderChangesTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-11-28';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_purchase_quantity_can_be_reduced_to_confirmed_receipt_quantity_and_is_audited(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $order = $this->purchase($buyer);
        $line = $order->lines->sole();
        $inventory = app(InventoryWorkflow::class);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', self::DATE, [
            ['order_line_id' => $line->id, 'quantity' => '8'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);
        $this->actingAs($buyer);

        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertSee('已收待驗量')
            ->assertSee('8.000')
            ->callAction('reducePurchaseQuantities', data: [
                'reason' => '供應商確定不再補貨',
                'quantities' => [$line->id => '8'],
            ])->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));

        $this->assertSame('8.000', $line->fresh()->quantity);
        $this->assertSame('40', $line->fresh()->amount);
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertDatabaseCount(InventoryMovement::class, 0);
        $audit = AuditLog::query()->where('action', 'order.quantities_reduced')->sole();
        $this->assertSame($buyer->id, $audit->user_id);
        $this->assertSame('供應商確定不再補貨', $audit->data['reason']);
        $this->assertSame('10.000', $audit->data['lines'][0]['quantity_before']);
        $this->assertSame('8.000', $audit->data['lines'][0]['quantity_after']);
        $this->assertSame('50', $audit->data['lines'][0]['amount_before']);
        $this->assertSame('40', $audit->data['lines'][0]['amount_after']);

        $review = $inventory->previewPurchaseAcceptance($buyer, $order);
        $inventory->acceptPurchase($buyer, $order, ReceiptAcceptance::comparisonFingerprint($review));
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertSame('8.000', $line->product->stockBalance()->sole()->quantity);
    }

    public function test_pending_receipt_blocks_excessive_reduction_close_and_void(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $manager = $this->account('manager');
        $order = $this->purchase($buyer);
        $line = $order->lines->sole();
        $orders = app(OrderWorkflow::class);
        $inventory = app(InventoryWorkflow::class);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', self::DATE, [
            ['order_line_id' => $line->id, 'quantity' => '8'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);

        foreach ([
            '已入庫及待驗合計' => fn () => $orders->reducePurchaseQuantities($buyer, $order, [$line->id => '7'], '假設短交 3 件'),
            '待驗收的收料單' => fn () => $orders->close($manager, $order, '取消剩餘採購'),
            '請先驗收入庫' => fn () => $orders->void($buyer, $order, '取消採購'),
        ] as $message => $operation) {
            try {
                $operation();
                $this->fail('作業應被拒絕');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $this->assertSame('10.000', $line->fresh()->quantity);
        $this->assertSame('confirmed', $order->fresh()->status);
        $inventory->void($warehouse, $receipt, '整批退供應商');
        $this->assertSame('closed', $orders->close($manager, $order, '取消剩餘採購')->status);
    }

    public function test_paid_and_gift_supplements_are_linked_and_gift_price_cannot_change(): void
    {
        $buyer = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $order = $this->purchase($buyer);
        $line = $order->lines->sole();
        $otherSupplier = Supplier::create(['name' => '另一家供應商']);
        $this->actingAs($buyer);

        foreach ([Order::PAID_SUPPLEMENT => '12', Order::GIFT_SUPPLEMENT => '0'] as $kind => $amount) {
            Livewire::test(ViewOrder::class, ['record' => $order->id])
                ->callAction('createSupplement', data: [
                    'kind' => $kind,
                    'order_date' => self::DATE,
                    'lines' => [['product_id' => $line->product_id, 'quantity' => '2', 'unit_price' => '6']],
                ])->assertHasNoActionErrors()->assertRedirect();

            $supplement = $order->supplements()->where('supplement_kind', $kind)->sole();
            $this->assertSame($order->supplier_id, $supplement->supplier_id);
            $this->assertTrue($order->is($supplement->supplementOf));
            $this->assertSame($amount, $supplement->total_amount);
            $this->assertSame('draft', $supplement->status);
        }

        $gift = $order->supplements()->where('supplement_kind', Order::GIFT_SUPPLEMENT)->sole();
        Livewire::test(EditOrder::class, ['record' => $gift->id])
            ->assertFormFieldDisabled('party_id')
            ->fillForm(['lines' => [['product_id' => $line->product_id, 'quantity' => '4']]])
            ->call('save')->assertHasNoFormErrors()->assertRedirect();
        $this->assertSame('4.000', $gift->lines()->sole()->quantity);

        $edited = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $otherSupplier->id, self::DATE, [
            ['product_id' => $line->product_id, 'quantity' => '3', 'unit_price' => '18'],
        ], $gift);
        $this->assertSame($order->supplier_id, $edited->supplier_id);
        $this->assertSame('0.0000', $edited->lines->sole()->unit_price);
        $this->assertSame('0', $edited->total_amount);
        $this->assertSame('confirmed', app(OrderWorkflow::class)->confirm($buyer, $edited)->status);
        $this->get(OrderResource::getUrl('view', ['record' => $order]))
            ->assertOk()->assertSee($gift->number)->assertSee('零元贈品補單');

        $inventory = app(InventoryWorkflow::class);
        $paid = $order->supplements()->where('supplement_kind', Order::PAID_SUPPLEMENT)->sole();
        app(OrderWorkflow::class)->confirm($buyer, $paid);
        foreach ([[$paid, '2', '12', '0.000', '2.000'], [$gift, '3', '0', '2.000', '5.000']] as [$supplement, $quantity, $amount, $before, $after]) {
            $receipt = $inventory->saveDraft($warehouse, 'receipt', self::DATE, [
                ['order_line_id' => $supplement->lines()->sole()->id, 'quantity' => $quantity],
            ], $supplement);
            $inventory->confirmReceipt($warehouse, $receipt);
            $this->assertSame($before, $line->product->stockBalance()->sole()->quantity);
            $review = $inventory->previewPurchaseAcceptance($buyer, $supplement);
            $inventory->acceptPurchase($buyer, $supplement, ReceiptAcceptance::comparisonFingerprint($review));
            $this->assertSame($after, $line->product->stockBalance()->sole()->quantity);
            $this->assertSame($amount, $receipt->total_amount);
        }

        $this->assertSame('50', $order->total_amount);
        $this->assertSame('0.000', $line->fresh()->processed_quantity);
    }

    private function purchase(User $buyer): Order
    {
        $supplier = Supplier::create(['name' => '採購測試供應商']);
        $product = Product::create(['sku' => 'PO-CHANGE', 'name' => '採購測試商品', 'unit' => '件']);
        $orders = app(OrderWorkflow::class);
        $draft = $orders->saveDraft($buyer, 'purchase', $supplier->id, self::DATE, [
            ['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '5'],
        ]);

        return $orders->confirm($buyer, $draft);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('key', $role)->sole());

        return $user;
    }
}
