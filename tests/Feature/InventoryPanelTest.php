<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryReports;
use App\Filament\Pages\OperationLogs;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InventoryPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_guests_use_the_login_page_and_cannot_self_register(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertSee('工廠 ERP');
        $this->get('/admin/register')->assertNotFound();

        $active = $this->account('warehouse');
        Livewire::test(Login::class)
            ->fillForm(['email' => $active->email, 'password' => 'inventory-test-password'])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect('/admin');
        $this->assertAuthenticatedAs($active);
    }

    public function test_disabled_accounts_and_warehouse_accounts_cannot_open_restricted_pages(): void
    {
        $warehouse = $this->account('warehouse');
        $this->actingAs($warehouse)
            ->get(OperationLogs::getUrl(panel: 'admin'))
            ->assertForbidden();

        $warehouse->update(['is_active' => false]);
        $this->actingAs($warehouse)->get('/admin')->assertForbidden();
    }

    public function test_manager_can_read_operation_logs(): void
    {
        $this->actingAs($this->account('manager'))
            ->get(OperationLogs::getUrl(panel: 'admin'))
            ->assertOk()
            ->assertSee('操作紀錄');
    }

    public function test_stock_export_uses_current_search_and_escapes_spreadsheet_formulas(): void
    {
        $product = Product::create(['sku' => '=1+1', 'name' => '＋驗證配件', 'unit' => '盒']);
        Product::create(['sku' => 'FILTERED', 'name' => '排除品號', 'unit' => '個']);
        $west = Warehouse::create(['code' => 'WEST', 'name' => '西區倉']);
        $manager = $this->account('manager');
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($manager, 'opening', '2026-11-25', [
            ['product_id' => $product->id, 'quantity' => '4'],
        ], warehouseId: $west->id);
        $inventory->post($manager, $opening);
        $westBalance = $product->stockBalances()->where('warehouse_id', $west->id)->sole();

        $this->actingAs($this->account('warehouse'));
        Livewire::test(InventoryReports::class)
            ->searchTable('驗證配件')
            ->filterTable('warehouse_id', $west->id)
            ->assertCanSeeTableRecords([$westBalance])
            ->assertCanNotSeeTableRecords([$product->stockBalance])
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('stock.csv', "\xEF\xBB\xBF品號,子件,單位,倉別,現有量\n'=1+1,'＋驗證配件,盒,西區倉,4.000\n");
    }

    public function test_receipt_report_and_csv_enforce_price_permission_and_date_filter(): void
    {
        $purchaser = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $manager = $this->account('manager');
        $supplier = Supplier::create(['name' => '台灣測試供應商']);
        $product = Product::create(['sku' => 'P-100', 'name' => '收貨測試子件', 'unit' => '盒']);

        $orders = app(OrderWorkflow::class);
        $inventory = app(InventoryWorkflow::class);
        $order = $orders->saveDraft($purchaser, 'purchase', $supplier->id, '2026-11-20', [
            ['product_id' => $product->id, 'quantity' => '1', 'unit_price' => '9876.5432'],
        ]);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', '2026-11-25', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '1'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);
        $acceptance = $inventory->acceptPurchase($purchaser, $order, [
            ['receipt_line_id' => $receipt->lines()->sole()->id, 'handling' => 'normal', 'warehouse_id' => Warehouse::defaultId()],
        ]);
        $inventory->reverseAcceptance($manager, $acceptance, '測試沖銷明細');
        $inventory->saveDraft($warehouse, 'receipt', '2026-11-25', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '1', 'suggested_handling' => 'gift'],
        ], $order);

        $warehouseHeader = '驗收日期,驗收單號,收料單號,採購單號,供應商,品號,子件,數量,單位,倉別,狀態';
        $row = "{$acceptance->accepted_at->toDateString()},{$acceptance->number},{$receipt->number},{$order->number},台灣測試供應商,P-100,收貨測試子件,1.000,盒,預設倉,已沖銷";
        $this->actingAs($warehouse);
        Livewire::withQueryParams(['report' => 'receipt'])->test(InventoryReports::class)
            ->assertSee('已沖銷')
            ->assertDontSee('9876.5432')
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('receipt.csv', "\xEF\xBB\xBF{$warehouseHeader}\n{$row}\n")
            ->filterTable('dates', ['from' => $acceptance->accepted_at->copy()->addDay()->toDateString()])
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('receipt.csv', "\xEF\xBB\xBF{$warehouseHeader}\n");

        $this->actingAs($manager);
        Livewire::withQueryParams(['report' => 'receipt'])->test(InventoryReports::class)
            ->assertSee('9876.5432')
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('receipt.csv', "\xEF\xBB\xBF{$warehouseHeader},\"單價 NT$\",\"未稅金額 NT$\"\n{$row},9876.5432,9877\n");

        $this->actingAs($purchaser)
            ->get(InventoryReports::getUrl(['report' => 'receipt'], panel: 'admin'))
            ->assertForbidden();
    }

    public function test_receipt_can_precede_warehouse_setup_and_gifts_reduce_average_receipt_cost(): void
    {
        Warehouse::query()->delete();
        $buyer = $this->account('purchasing');
        $receiver = $this->account('warehouse');
        $manager = $this->account('manager');
        $product = Product::create(['sku' => 'G-110', 'name' => '贈品成本測試', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '測試供應商']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-01', [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '100'],
        ]);
        $workflow = app(InventoryWorkflow::class);
        $receipt = $workflow->saveDraft($receiver, 'receipt', '2026-12-01', [
            ['order_line_id' => $order->lines->sole()->id, 'quantity' => '100'],
            ['order_line_id' => $order->lines->sole()->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
        ], $order);
        $receipt = $workflow->confirmReceipt($receiver, $receipt);
        $workflow->confirmReceipt($receiver, $receipt);
        $this->assertSame(1, $buyer->notifications()->count());
        $this->assertSame(0, $receiver->notifications()->count());
        $this->assertDatabaseCount('stock_balances', 0);
        $this->actingAs($buyer);
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)
            ->assertCanSeeTableRecords($receipt->lines)
            ->assertSee('贈品（預設）');
        $warehouse = Warehouse::create(['code' => 'A', 'name' => 'A 倉']);
        $accepted = $workflow->acceptPurchase($buyer, $order, $receipt->lines->map(fn ($line) => [
            'receipt_line_id' => $line->id, 'handling' => $line->receipt_kind, 'warehouse_id' => $warehouse->id,
        ])->all());
        $this->actingAs($manager);
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)->assertSee('90.9091');
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)
            ->assertCanNotSeeTableRecords($receipt->lines);
        $workflow->reverseAcceptance($manager, $accepted, '更正入庫倉');
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)->assertDontSee('90.9091');
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)
            ->assertCanSeeTableRecords($receipt->lines);
    }

    public function test_reports_count_only_physical_postings_for_automatic_supplements_and_returns(): void
    {
        $buyer = $this->account('purchasing');
        $receiver = $this->account('warehouse');
        $manager = $this->account('manager');
        $product = Product::create(['sku' => 'REPORT-SUP', 'name' => '補單報表子件', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '報表供應商']);
        $order = app(OrderWorkflow::class)->saveDraft($buyer, 'purchase', $supplier->id, '2026-12-01', [
            ['product_id' => $product->id, 'quantity' => '100', 'unit_price' => '100'],
        ]);
        $workflow = app(InventoryWorkflow::class);
        $receipt = $workflow->confirmReceipt($receiver, $workflow->saveDraft($receiver, 'receipt', '2026-12-01', [
            ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '100'],
            ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '10', 'suggested_handling' => 'gift'],
        ], $order));
        $parent = $workflow->acceptPurchase($buyer, $order, $receipt->lines->map(fn ($line) => [
            'receipt_line_id' => $line->id, 'handling' => $line->receipt_kind === 'normal' ? 'normal' : 'defer',
            'warehouse_id' => Warehouse::defaultId(),
        ])->all());
        $marker = $parent->lines()->where('handling', 'defer')->sole();
        $child = ReceiptAcceptance::findOrFail($marker->supplement_acceptance_id);
        $posting = $parent->lines()->where('handling', 'normal')->get()->merge($child->lines);
        $this->actingAs($manager);
        Livewire::withQueryParams(['report' => 'receipt'])->test(InventoryReports::class)
            ->assertCountTableRecords(2)->assertCanSeeTableRecords($posting)->assertCanNotSeeTableRecords([$marker]);
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)
            ->assertSee('110.000')->assertSee('100.0000')->assertDontSee('52.3810');
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)->assertCountTableRecords(0);

        $workflow->reverseAcceptance($manager, $child, '補單倉別更正');
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$marker->receiptLine]);
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)->assertSee('100.0000');

        $returnedReceipt = $workflow->confirmReceipt($receiver, $workflow->saveDraft($receiver, 'receipt', '2026-12-01', [
            ['order_line_id' => $order->lines()->sole()->id, 'quantity' => '5', 'suggested_handling' => 'gift'],
        ], $order));
        $returned = $workflow->acceptPurchase($buyer, $order, [
            ['receipt_line_id' => $returnedReceipt->lines()->sole()->id, 'handling' => 'return'],
        ]);
        Livewire::withQueryParams(['report' => 'receipt'])->test(InventoryReports::class)
            ->assertCountTableRecords(2)->assertCanNotSeeTableRecords($returned->lines);
        Livewire::withQueryParams(['report' => 'pending'])->test(InventoryReports::class)
            ->assertCanNotSeeTableRecords($returnedReceipt->lines);
        $this->assertSame('100.000', $product->stockBalance()->sole()->quantity);
    }

    private function account(string $key): User
    {
        $role = Role::firstOrCreate(['key' => $key], ['name' => Role::LABELS[$key]]);
        $user = User::factory()->create(['password' => 'inventory-test-password']);
        $user->roles()->attach($role);

        return $user;
    }
}
