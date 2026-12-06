<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryWorkflow;
use App\Services\OrderWorkflow;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RetireSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_retirement_clears_sales_only_and_preserves_accounts_purchase_and_stock_consistency(): void
    {
        $this->seed(RoleSeeder::class);
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::whereIn('key', ['admin', 'manager', 'purchasing'])->pluck('id'));
        $obsoleteRole = Role::create(['key' => 'sales', 'name' => '業務']);
        $actor->roles()->attach($obsoleteRole);
        $beforeAccount = $actor->fresh()->getRawOriginal();
        $product = Product::create(['sku' => 'KEEP', 'name' => '保留子件', 'unit' => '件']);
        $supplier = Supplier::create(['name' => '保留供應商']);
        $purchase = app(OrderWorkflow::class)->saveDraft($actor, 'purchase', $supplier->id, '2026-12-06', [
            ['product_id' => $product->id, 'quantity' => '20', 'unit_price' => '10'],
        ]);
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($actor, 'opening', '2026-12-06', [['product_id' => $product->id, 'quantity' => '20']]);
        $inventory->post($actor, $opening);
        $customerId = DB::table('customers')->insertGetId(['name' => '舊客戶', 'is_active' => true]);
        $saleId = DB::table('orders')->insertGetId([
            'number' => 'SO-LEGACY', 'type' => 'sales', 'status' => 'confirmed', 'order_date' => '2026-12-06',
            'customer_id' => $customerId, 'party_name' => '舊客戶', 'created_by' => $actor->id,
        ]);
        $orderLineId = DB::table('order_lines')->insertGetId([
            'order_id' => $saleId, 'product_id' => $product->id, 'product_sku' => 'KEEP', 'product_name' => '保留子件',
            'unit' => '件', 'quantity' => '5', 'unit_price' => '10', 'amount' => '50',
        ]);
        $documentId = DB::table('inventory_documents')->insertGetId([
            'number' => 'SH-LEGACY', 'type' => 'shipment', 'status' => 'posted', 'document_date' => '2026-12-06',
            'order_id' => $saleId, 'warehouse_id' => $opening->warehouse_id, 'created_by' => $actor->id,
        ]);
        $lineId = DB::table('inventory_document_lines')->insertGetId([
            'inventory_document_id' => $documentId, 'order_line_id' => $orderLineId, 'product_id' => $product->id,
            'product_sku' => 'KEEP', 'product_name' => '保留子件', 'unit' => '件', 'quantity' => '5',
        ]);
        InventoryMovement::create([
            'product_id' => $product->id, 'warehouse_id' => $opening->warehouse_id, 'inventory_document_line_id' => $lineId,
            'quantity' => '-5', 'posted_at' => now(), 'user_id' => $actor->id,
        ]);
        $product->stockBalance()->update(['quantity' => '15']);
        $this->artisan('inventory:retire-sales')->assertSuccessful();
        $this->assertDatabaseHas('orders', ['id' => $saleId]);
        $this->assertSame('15.000', $product->stockBalance()->sole()->quantity);
        $this->artisan('inventory:retire-sales', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseMissing('orders', ['id' => $saleId]);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseMissing('roles', ['key' => 'sales']);
        $this->assertDatabaseHas('roles', ['key' => 'material_issuer']);
        $this->assertDatabaseHas('orders', ['id' => $purchase->id]);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertSame('20.000', $product->stockBalance()->sole()->quantity);
        $this->assertSame($beforeAccount, $actor->fresh()->getRawOriginal());
        $this->assertFalse($actor->fresh()->hasRole('material_issuer'));
        $this->artisan('inventory:retire-sales', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_old_sales_routes_and_workflow_are_unavailable(): void
    {
        $this->seed(RoleSeeder::class);
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::where('key', 'manager')->sole());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($actor)->get('/admin/customers')->assertNotFound();
        $this->assertFalse(Gate::forUser($actor)->allows('viewType', [Order::class, 'sales']));
        $this->assertSame(['purchase'], OrderResource::viewableTypes());
        $this->expectException(ValidationException::class);
        app(OrderWorkflow::class)->saveDraft($actor, 'sales', 1, '2026-12-06', [['product_id' => 1, 'quantity' => '1']]);
    }
}
