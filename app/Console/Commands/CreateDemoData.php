<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\ManufacturingWorkflow;
use App\Services\OrderWorkflow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CreateDemoData extends Command
{
    protected $signature = 'inventory:demo {email : 已具備四個作業角色的示範操作者}';

    protected $description = '在本機建立可驗收的範例工廠 ERP 資料';

    public function handle(OrderWorkflow $orders, InventoryWorkflow $inventory): int
    {
        if (! app()->environment('local')) {
            $this->components->error('此指令只在 local 環境提供。');

            return self::FAILURE;
        }

        $actor = User::where('email', $this->argument('email'))->first();
        if (! $actor || ! collect(['manager', 'purchasing', 'material_issuer', 'warehouse'])->every(fn (string $role): bool => $actor->hasRole($role))) {
            $this->components->error('請使用具有主管、採購、領料、倉管角色的啟用帳號。');

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($actor, $orders, $inventory): bool {
            Role::where('key', 'manager')->lockForUpdate()->firstOrFail();
            if (Product::where('sku', 'DEMO-BOLT-001')->exists()) {
                return false;
            }

            $warehouseId = Warehouse::defaultId() ?? Warehouse::create(['code' => 'DEMO', 'name' => '示範倉'])->id;
            $today = today()->toDateString();
            $product = Product::create(['sku' => 'DEMO-BOLT-001', 'name' => '示範六角螺栓', 'unit' => '盒']);
            $supplier = Supplier::create(['name' => '示範五金供應商']);

            $opening = $inventory->saveDraft($actor, 'opening', $today, [['product_id' => $product->id, 'quantity' => '30']]);
            $inventory->post($actor, $opening);

            $purchase = $orders->saveDraft($actor, 'purchase', $supplier->id, $today, [
                ['product_id' => $product->id, 'quantity' => '20', 'unit_price' => '75.50'],
            ]);
            $selected = [];
            foreach (['8', '12'] as $quantity) {
                $receipt = $inventory->saveDraft($actor, 'receipt', $today, [
                    ['order_line_id' => $purchase->lines->first()->id, 'quantity' => $quantity],
                ], $purchase);
                $line = $inventory->confirmReceipt($actor, $receipt)->lines->sole();
                $selected[] = ['receipt_line_id' => $line->id, 'handling' => 'normal', 'warehouse_id' => $warehouseId];
            }
            $inventory->acceptPurchase($actor, $purchase, $selected);

            $factory = app(ManufacturingWorkflow::class);
            $production = $factory->saveProductionProduct($actor, [
                'code' => 'DEMO-ASSEMBLY', 'name' => '示範組件', 'unit' => '件', 'is_active' => true,
            ], [['product_id' => $product->id, 'quantity' => '1']]);
            $manufacturing = $factory->saveManufacturingOrder($actor, $production->id, $today, '12');
            $factory->confirmManufacturingOrder($actor, $manufacturing);
            $issue = $factory->saveMaterialDocument($actor, 'issue', $today, [[
                'product_id' => $product->id, 'warehouse_id' => $warehouseId, 'quantity' => '12',
            ]], $manufacturing);
            $factory->submitMaterialDocument($actor, $issue);
            $factory->confirmMaterialDocument($actor, $issue);

            return true;
        }, attempts: 3);

        $this->components->info($created
            ? '示範資料已建立。品號 DEMO-BOLT-001 現有 38 盒，採購已入庫 20 盒、製令已領料 12 盒。'
            : '品號 DEMO-BOLT-001 已存在，保留目前資料。');

        return self::SUCCESS;
    }
}
