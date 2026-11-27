<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryReports;
use App\Filament\Pages\OperationLogs;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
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
        $this->get('/admin/login')->assertOk()->assertSee('進銷存管理');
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

        $this->actingAs($this->account('warehouse'));
        Livewire::test(InventoryReports::class)
            ->searchTable('驗證配件')
            ->assertCanSeeTableRecords([$product->stockBalance])
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('stock.csv', "\xEF\xBB\xBF品號,商品,單位,現有量\n'=1+1,'＋驗證配件,盒,0.000\n");
    }

    public function test_receipt_report_and_csv_enforce_price_permission_and_date_filter(): void
    {
        $purchaser = $this->account('purchasing');
        $warehouse = $this->account('warehouse');
        $manager = $this->account('manager');
        $supplier = Supplier::create(['name' => '台灣測試供應商']);
        $product = Product::create(['sku' => 'P-100', 'name' => '收貨測試商品', 'unit' => '盒']);

        $orders = app(OrderWorkflow::class);
        $inventory = app(InventoryWorkflow::class);
        $order = $orders->saveDraft($purchaser, 'purchase', $supplier->id, '2026-11-20', [
            ['product_id' => $product->id, 'quantity' => '3', 'unit_price' => '9876.5432'],
        ]);
        $order = $orders->confirm($purchaser, $order);
        $receipt = $inventory->saveDraft($warehouse, 'receipt', '2026-11-25', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '1'],
        ], $order);
        $inventory->confirmReceipt($warehouse, $receipt);
        $sales = $this->account('sales');
        $receipt = $inventory->acceptReceipt($sales, $inventory->createAcceptance($sales, $receipt));
        $inventory->reverse($manager, $receipt, '測試沖銷明細');
        $inventory->saveDraft($warehouse, 'receipt', '2026-11-25', [
            ['order_line_id' => $order->lines->first()->id, 'quantity' => '1'],
        ], $order);

        $warehouseHeader = '單據日期,單據號碼,來源訂單,往來對象,品號,商品,數量,單位,狀態';
        $row = "2026-11-25,{$receipt->number},{$order->number},台灣測試供應商,P-100,收貨測試商品,1.000,盒,已沖銷";
        $this->actingAs($warehouse);
        Livewire::withQueryParams(['report' => 'receipt'])->test(InventoryReports::class)
            ->assertSee('已沖銷')
            ->assertDontSee('9876.5432')
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded('receipt.csv', "\xEF\xBB\xBF{$warehouseHeader}\n{$row}\n")
            ->filterTable('dates', ['from' => '2026-11-26'])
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

    private function account(string $key): User
    {
        $role = Role::firstOrCreate(['key' => $key], ['name' => Role::LABELS[$key]]);
        $user = User::factory()->create(['password' => 'inventory-test-password']);
        $user->roles()->attach($role);

        return $user;
    }
}
