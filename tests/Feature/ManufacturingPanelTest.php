<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryReports;
use App\Filament\Resources\ManufacturingOrders\ManufacturingOrderResource;
use App\Filament\Resources\ManufacturingOrders\Pages\CreateManufacturingOrder;
use App\Filament\Resources\ManufacturingOrders\Pages\EditManufacturingOrder;
use App\Filament\Resources\ManufacturingOrders\Pages\ViewManufacturingOrder;
use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\MaterialDocuments\Pages\CreateMaterialDocument;
use App\Filament\Resources\MaterialDocuments\Pages\ListMaterialDocuments;
use App\Filament\Resources\MaterialDocuments\Pages\ViewMaterialDocument;
use App\Filament\Resources\ProductionProducts\Pages\CreateProductionProduct;
use App\Filament\Resources\ProductionProducts\ProductionProductResource;
use App\Models\InventoryMovement;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Models\Product;
use App\Models\ProductionProduct;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\ManufacturingWorkflow;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ManufacturingPanelTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-06';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_manager_can_create_a_recipe_and_confirm_a_manufacturing_order_from_the_forms(): void
    {
        $manager = $this->account('manager');
        $part = Product::create(['sku' => 'FORM-PART', 'name' => '表單子件', 'unit' => '個']);
        $this->actingAs($manager);
        Livewire::test(CreateProductionProduct::class)
            ->fillForm([
                'code' => 'FORM-PRODUCT', 'name' => '表單產品', 'unit' => '件', 'is_active' => true,
                'lines' => [['product_id' => $part->id, 'quantity' => '2']],
            ])->call('create')->assertHasNoFormErrors()->assertRedirect();
        $product = ProductionProduct::query()->sole();
        Livewire::test(CreateManufacturingOrder::class)
            ->fillForm(['production_product_id' => $product->id, 'quantity' => '10', 'document_date' => self::DATE])
            ->call('create')->assertHasNoFormErrors()->assertRedirect();
        $order = ManufacturingOrder::query()->sole();
        $this->assertSame('20.000', $order->lines()->sole()->quantity);
        Livewire::test(ViewManufacturingOrder::class, ['record' => $order->id])
            ->assertActionVisible('confirm')->callAction('confirm')->assertHasNoActionErrors();
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_issuer_creates_an_unlinked_issue_and_warehouse_returns_it_for_correction(): void
    {
        $issuer = $this->account('material_issuer');
        $warehouse = $this->account('warehouse');
        $store = Warehouse::create(['code' => 'FORM-WH', 'name' => '表單倉庫']);
        $part = Product::create(['sku' => 'FORM-ISSUE', 'name' => '申請子件', 'unit' => '個']);
        $this->actingAs($issuer);
        Livewire::test(CreateMaterialDocument::class)
            ->fillForm([
                'type' => 'issue', 'document_date' => self::DATE, 'manufacturing_order_id' => null,
                'lines' => [['product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '5']],
            ])->call('create')->assertHasNoFormErrors()->assertRedirect();
        $issue = MaterialDocument::query()->sole();
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertActionHidden('confirm')
            ->assertActionVisible('submit')->callAction('submit')->assertHasNoActionErrors();
        $this->assertSame('submitted', $issue->fresh()->status);
        $this->actingAs($warehouse);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertActionVisible('confirm')
            ->callAction('returnForCorrection', data: ['reason' => '請更正數量'])
            ->assertHasNoActionErrors();
        $this->assertSame('returned', $issue->fresh()->status);
        $this->assertSame('請更正數量', $issue->fresh()->returned_reason);
    }

    public function test_issuers_only_see_their_own_documents_and_cannot_manage_recipes_or_manufacturing_orders(): void
    {
        $first = $this->account('material_issuer');
        $second = $this->account('material_issuer');
        $part = Product::create(['sku' => 'PRIVATE-PART', 'name' => '領料權限子件', 'unit' => '個']);
        $store = Warehouse::create(['code' => 'PRIVATE-WH', 'name' => '權限倉庫']);
        $lines = [['product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '1']];
        $workflow = app(ManufacturingWorkflow::class);
        $mine = $workflow->saveMaterialDocument($first, 'issue', self::DATE, $lines);
        $theirs = $workflow->saveMaterialDocument($second, 'issue', self::DATE, $lines);
        $this->actingAs($first);
        Livewire::test(ListMaterialDocuments::class)
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $this->get(MaterialDocumentResource::getUrl('view', ['record' => $theirs]))->assertNotFound();
        $this->get(ProductionProductResource::getUrl('create'))->assertForbidden();
        $this->get(ManufacturingOrderResource::getUrl('create'))->assertForbidden();
        $this->actingAs($this->account('warehouse'));
        Livewire::test(ListMaterialDocuments::class)->assertCanSeeTableRecords([$mine, $theirs]);
    }

    public function test_warehouse_can_confirm_an_issue_and_its_return_through_actions(): void
    {
        $manager = $this->account('manager');
        $issuer = $this->account('material_issuer');
        $warehouse = $this->account('warehouse');
        $store = Warehouse::create(['code' => 'POST-WH', 'name' => '發退料倉庫']);
        $part = Product::create(['sku' => 'POST-PART', 'name' => '發退料子件', 'unit' => '個']);
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($manager, 'opening', self::DATE, [[
            'product_id' => $part->id, 'quantity' => '20',
        ]], warehouseId: $store->id);
        $inventory->post($manager, $opening);
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $workflow->saveMaterialDocument($issuer, 'issue', self::DATE, [[
            'product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '8',
        ]]);
        $workflow->submitMaterialDocument($issuer, $issue);
        $this->actingAs($warehouse);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->callAction('confirm')->assertHasNoActionErrors();
        $this->assertSame('12.000', StockBalance::where('product_id', $part->id)->where('warehouse_id', $store->id)->sole()->quantity);
        $this->actingAs($issuer);
        Livewire::withQueryParams(['type' => 'return', 'return_of' => $issue->id])->test(CreateMaterialDocument::class)
            ->fillForm([
                'type' => 'return', 'return_of_id' => $issue->id, 'document_date' => self::DATE,
                'lines' => [['issue_line_id' => $issue->lines()->sole()->id, 'quantity' => '3']],
            ])->call('create')->assertHasNoFormErrors()->assertRedirect();
        $return = MaterialDocument::where('type', 'return')->sole();
        Livewire::test(ViewMaterialDocument::class, ['record' => $return->id])
            ->callAction('submit')->assertHasNoActionErrors();
        $this->actingAs($warehouse);
        Livewire::test(ViewMaterialDocument::class, ['record' => $return->id])
            ->callAction('confirm')->assertHasNoActionErrors();
        $this->assertSame('15.000', StockBalance::where('product_id', $part->id)->where('warehouse_id', $store->id)->sole()->quantity);
    }

    public function test_own_draft_can_be_cancelled_without_changing_inventory(): void
    {
        $issuer = $this->account('material_issuer');
        $part = Product::create(['sku' => 'CANCEL-PART', 'name' => '取消測試子件', 'unit' => '個']);
        $store = Warehouse::create(['code' => 'CANCEL-WH', 'name' => '取消測試倉']);
        $issue = app(ManufacturingWorkflow::class)->saveMaterialDocument($issuer, 'issue', self::DATE, [[
            'product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '2',
        ]]);
        $this->actingAs($issuer);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertActionVisible('void')
            ->callAction('void', data: ['reason' => '不再需要此批材料'])
            ->assertHasNoActionErrors();
        $this->assertSame('void', $issue->fresh()->status);
        $this->assertSame('不再需要此批材料', $issue->fresh()->reason);
        $this->assertDatabaseCount('inventory_movements', 0);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertActionHidden('submit')->assertActionHidden('void');
    }

    public function test_closed_manufacturing_source_is_rejected_instead_of_saving_an_unlinked_issue(): void
    {
        $manager = $this->account('manager');
        $issuer = $this->account('material_issuer');
        $part = Product::create(['sku' => 'STALE-PART', 'name' => '過期來源子件', 'unit' => '個']);
        $store = Warehouse::create(['code' => 'STALE-WH', 'name' => '過期來源倉']);
        $workflow = app(ManufacturingWorkflow::class);
        $product = $workflow->saveProductionProduct($manager, [
            'code' => 'STALE-PRODUCT', 'name' => '過期製令產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $part->id, 'quantity' => '1']]);
        $order = $workflow->confirmManufacturingOrder($manager,
            $workflow->saveManufacturingOrder($manager, $product->id, self::DATE, '10'));
        $this->actingAs($issuer);
        $page = Livewire::test(CreateMaterialDocument::class)->fillForm([
            'type' => 'issue', 'document_date' => self::DATE, 'manufacturing_order_id' => $order->id,
            'lines' => [['product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '2']],
        ]);
        $workflow->closeManufacturingOrder($manager, $order);
        $page->call('create')->assertHasFormErrors(['manufacturing_order_id']);
        $this->assertDatabaseCount('material_documents', 0);
    }

    public function test_posted_materials_appear_in_stock_movements_and_issue_return_reports_and_csv(): void
    {
        $manager = $this->account('manager');
        $issuer = $this->account('material_issuer');
        $issuer->update(['name' => '申請人']);
        $warehouse = $this->account('warehouse');
        $part = Product::create(['sku' => 'REPORT-PART', 'name' => '報表子件', 'unit' => '個']);
        $store = Warehouse::create(['code' => 'REPORT-WH', 'name' => '報表倉']);
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($manager, 'opening', self::DATE, [[
            'product_id' => $part->id, 'quantity' => '20',
        ]], warehouseId: $store->id);
        $inventory->post($manager, $opening);
        $workflow = app(ManufacturingWorkflow::class);
        $issue = $workflow->saveMaterialDocument($issuer, 'issue', self::DATE, [[
            'product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '8',
        ]]);
        $workflow->submitMaterialDocument($issuer, $issue);
        $workflow->confirmMaterialDocument($warehouse, $issue);
        $return = $workflow->saveMaterialDocument($issuer, 'return', self::DATE, [[
            'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => '3',
        ]], returnOf: $issue);
        $workflow->submitMaterialDocument($issuer, $return);
        $workflow->confirmMaterialDocument($warehouse, $return);
        $draft = $workflow->saveMaterialDocument($issuer, 'issue', self::DATE, [[
            'product_id' => $part->id, 'warehouse_id' => $store->id, 'quantity' => '1',
        ]]);
        $this->actingAs($warehouse);
        foreach (['issue' => $issue, 'return' => $return] as $report => $document) {
            $quantity = $document->lines()->sole()->quantity;
            $csv = "\xEF\xBB\xBF單據日期,單號,製令單號,品號,子件,數量,單位,倉庫,申請人\n";
            $csv .= self::DATE.",{$document->number},,REPORT-PART,報表子件,{$quantity},個,報表倉,申請人\n";
            Livewire::withQueryParams(['report' => $report])->test(InventoryReports::class)
                ->assertCanSeeTableRecords($document->lines)
                ->assertCanNotSeeTableRecords($draft->lines)
                ->callAction(TestAction::make('exportCsv')->table())
                ->assertFileDownloaded($report.'.csv', $csv);
        }
        Livewire::withQueryParams(['report' => 'movements'])->test(InventoryReports::class)
            ->assertCanSeeTableRecords(InventoryMovement::whereNotNull('material_document_line_id')->get())
            ->assertSee($issue->number)->assertSee($return->number)
            ->callAction(TestAction::make('exportCsv')->table())->assertFileDownloaded('movements.csv');
        $balance = StockBalance::where('product_id', $part->id)->where('warehouse_id', $store->id)->sole();
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)
            ->assertCanSeeTableRecords([$balance])->assertSee('15.000');
    }

    public function test_manufacturing_quantity_changes_scale_existing_custom_lines_without_reloading_changed_recipe(): void
    {
        $manager = $this->account('manager');
        $part = Product::create(['sku' => 'SNAPSHOT-A', 'name' => '原配方子件', 'unit' => '個']);
        $extra = Product::create(['sku' => 'SNAPSHOT-B', 'name' => '手動追加子件', 'unit' => '個']);
        $workflow = app(ManufacturingWorkflow::class);
        $product = $workflow->saveProductionProduct($manager, [
            'code' => 'SNAPSHOT-PRODUCT', 'name' => '快照產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $part->id, 'quantity' => '2']]);
        $order = $workflow->saveManufacturingOrder($manager, $product->id, self::DATE, '10', lines: [
            ['product_id' => $part->id, 'quantity' => '25'],
            ['product_id' => $extra->id, 'quantity' => '3'],
        ]);
        $workflow->saveProductionProduct($manager, [
            'code' => $product->code, 'name' => $product->name, 'unit' => $product->unit, 'is_active' => true,
        ], [['product_id' => $part->id, 'quantity' => '9']], $product);
        $this->actingAs($manager);
        Livewire::test(EditManufacturingOrder::class, ['record' => $order->id])
            ->set('data.quantity', '20')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('20.000', $order->fresh()->quantity);
        $this->assertSame([
            $part->id => '50.000', $extra->id => '6.000',
        ], $order->lines()->pluck('quantity', 'product_id')->all());
        Livewire::test(CreateManufacturingOrder::class)
            ->fillForm([
                'production_product_id' => $product->id, 'quantity' => '10', 'document_date' => self::DATE,
                'lines' => [
                    ['product_id' => $part->id, 'quantity' => '25'],
                    ['product_id' => $extra->id, 'quantity' => '3'],
                ],
            ])
            ->set('data.quantity', '20')
            ->call('create')->assertHasNoFormErrors();
        $created = ManufacturingOrder::query()->whereKeyNot($order->id)->sole();
        $this->assertSame([
            $part->id => '50.000', $extra->id => '6.000',
        ], $created->lines()->pluck('quantity', 'product_id')->all());
    }

    private function account(string $key): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $key)->sole());

        return $user->refresh();
    }
}
