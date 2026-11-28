<?php

namespace Tests\Feature;

use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WarehouseMigrationTest extends TestCase
{
    public function test_existing_stock_documents_and_movements_keep_their_quantities_in_the_default_warehouse(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.legacy_warehouse' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('legacy_warehouse');
        Schema::clearResolvedInstance('db.schema');

        try {
            foreach ([
                '0001_01_01_000000_create_users_table.php',
                '2026_11_25_000100_create_master_tables.php',
                '2026_11_25_000200_create_order_and_inventory_tables.php',
            ] as $file) {
                (require database_path('migrations/'.$file))->up();
            }

            $userId = DB::table('users')->insertGetId([
                'name' => '匯入管理員', 'email' => 'legacy@example.test', 'password' => 'unused',
            ]);
            $productId = DB::table('products')->insertGetId([
                'sku' => 'LEGACY', 'name' => '原有商品', 'unit' => '箱',
            ]);
            $documentId = DB::table('inventory_documents')->insertGetId([
                'number' => 'LEGACY-OPEN', 'type' => 'opening', 'status' => 'posted',
                'document_date' => '2026-11-25', 'created_by' => $userId,
            ]);
            $lineId = DB::table('inventory_document_lines')->insertGetId([
                'inventory_document_id' => $documentId, 'product_id' => $productId,
                'product_sku' => 'LEGACY', 'product_name' => '原有商品', 'unit' => '箱', 'quantity' => '7.125',
            ]);
            $movementId = DB::table('inventory_movements')->insertGetId([
                'inventory_document_line_id' => $lineId, 'product_id' => $productId, 'quantity' => '7.125',
                'posted_at' => '2026-11-25 10:00:00', 'user_id' => $userId,
            ]);
            DB::table('stock_balances')->insert(['product_id' => $productId, 'quantity' => '7.125']);

            $migration = require database_path('migrations/2026_11_29_000000_add_warehouses_to_inventory.php');
            $migration->up();

            $default = Warehouse::query()->where('code', Warehouse::DEFAULT_CODE)->sole();
            $balance = Product::query()->findOrFail($productId)->stockBalances()->sole();
            $document = InventoryDocument::query()->findOrFail($documentId);
            $movement = InventoryMovement::query()->findOrFail($movementId);
            $this->assertTrue($default->is($balance->warehouse));
            $this->assertSame('7.125', $balance->quantity);
            $this->assertSame('LEGACY-OPEN', $document->number);
            $this->assertTrue($default->is($document->warehouse));
            $this->assertTrue($default->is($movement->warehouse));
            $this->assertSame('7.125', $movement->quantity);

            $migration->down();

            $this->assertFalse(Schema::hasTable('warehouses'));
            $this->assertSame('7.125', (string) DB::table('stock_balances')->where('product_id', $productId)->value('quantity'));
            $this->assertSame('7.125', (string) DB::table('inventory_movements')->where('id', $movementId)->value('quantity'));
        } finally {
            DB::purge('legacy_warehouse');
            DB::setDefaultConnection($originalConnection);
            Schema::clearResolvedInstance('db.schema');
        }
    }
}
