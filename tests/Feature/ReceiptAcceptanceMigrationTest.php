<?php

namespace Tests\Feature;

use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReceiptAcceptanceMigrationTest extends TestCase
{
    public function test_legacy_partial_purchase_can_accept_remaining_receipt_without_reposting_history(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.legacy_acceptance' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('legacy_acceptance');
        Schema::clearResolvedInstance('db.schema');

        try {
            foreach ([
                '0001_01_01_000000_create_users_table.php',
                '2026_11_25_000010_create_roles_and_audit_logs.php',
                '2026_11_25_000100_create_master_tables.php',
                '2026_11_25_000200_create_order_and_inventory_tables.php',
                '2026_11_28_000000_create_receipt_acceptances_table.php',
            ] as $migration) {
                (require database_path('migrations/'.$migration))->up();
            }

            $buyer = User::factory()->create();
            $buyer->roles()->attach(Role::query()->create(['key' => 'purchasing', 'name' => '採購']));
            $orderId = DB::table('orders')->insertGetId([
                'number' => 'LEGACY-PO', 'type' => 'purchase', 'status' => 'confirmed',
                'order_date' => '2026-11-25', 'party_name' => '舊供應商', 'created_by' => $buyer->id,
            ]);
            $productId = DB::table('products')->insertGetId([
                'sku' => 'LEGACY-PART', 'name' => '原有品項', 'unit' => '盒',
            ]);
            $product = ['product_id' => $productId, 'product_sku' => 'LEGACY-PART', 'product_name' => '原有品項', 'unit' => '盒'];
            $orderLineId = DB::table('order_lines')->insertGetId($product + [
                'order_id' => $orderId, 'quantity' => '10.000', 'unit_price' => '100.0000',
                'amount' => '1000', 'processed_quantity' => '4.000',
            ]);

            $receipt = [
                'type' => 'receipt', 'order_id' => $orderId, 'document_date' => '2026-11-25',
                'created_by' => $buyer->id,
            ];
            $postedReceiptId = DB::table('inventory_documents')->insertGetId($receipt + [
                'number' => 'LEGACY-RC-POSTED', 'status' => 'posted',
                'posted_by' => $buyer->id, 'posted_at' => '2026-11-25 10:00:00',
            ]);
            $pendingReceiptId = DB::table('inventory_documents')->insertGetId($receipt + [
                'number' => 'LEGACY-RC-PENDING', 'status' => 'pending_post',
            ]);
            $receiptLine = $product + ['order_line_id' => $orderLineId, 'unit_price' => '100.0000'];
            $postedReceiptLineId = DB::table('inventory_document_lines')->insertGetId($receiptLine + [
                'inventory_document_id' => $postedReceiptId, 'quantity' => '4.000', 'amount' => '400',
            ]);
            $pendingReceiptLineId = DB::table('inventory_document_lines')->insertGetId($receiptLine + [
                'inventory_document_id' => $pendingReceiptId, 'quantity' => '6.000', 'amount' => '600',
            ]);
            $legacyMovementId = DB::table('inventory_movements')->insertGetId([
                'inventory_document_line_id' => $postedReceiptLineId, 'product_id' => $productId,
                'quantity' => '4.000', 'posted_at' => '2026-11-25 10:00:00', 'user_id' => $buyer->id,
            ]);
            DB::table('stock_balances')->insert(['product_id' => $productId, 'quantity' => '4.000']);

            $acceptedComparison = [['product' => 'LEGACY-PART 原有品項', 'received' => '4.000']];
            DB::table('receipt_acceptances')->insert([
                'number' => 'LEGACY-AC-POSTED', 'receipt_id' => $postedReceiptId, 'created_by' => $buyer->id,
                'accepted_by' => $buyer->id, 'accepted_at' => '2026-11-25 10:00:00',
                'comparison' => json_encode($acceptedComparison, JSON_THROW_ON_ERROR),
            ]);
            DB::table('receipt_acceptances')->insert([
                'number' => 'LEGACY-AC-PENDING', 'receipt_id' => $pendingReceiptId, 'created_by' => $buyer->id,
            ]);

            foreach ([
                '2026_11_28_000200_group_receipt_acceptances_by_purchase_order.php',
                '2026_11_28_000300_add_supplement_fields_to_orders.php',
                '2026_11_29_000000_add_warehouses_to_inventory.php',
                '2026_12_01_000000_accept_individual_receipt_lines.php',
            ] as $migration) {
                (require database_path('migrations/'.$migration))->up();
            }

            $defaultWarehouse = Warehouse::query()->where('code', Warehouse::DEFAULT_CODE)->sole();
            $balance = StockBalance::query()->where('product_id', $productId)->sole();
            $order = Order::query()->findOrFail($orderId);
            $workflow = app(InventoryWorkflow::class);
            $preview = $workflow->previewPurchaseAcceptance($buyer, $order);
            $this->assertTrue($balance->warehouse->is($defaultWarehouse));
            $this->assertSame('4.000', $balance->quantity);
            $this->assertSame([$pendingReceiptId], array_column($preview['receipts'], 'id'));
            $this->assertSame([$pendingReceiptLineId], array_column($preview['receipts'][0]['lines'], 'id'));

            $acceptance = $workflow->acceptPurchase($buyer, $order, [
                ['receipt_line_id' => $pendingReceiptLineId, 'handling' => 'normal', 'warehouse_id' => $defaultWarehouse->id],
            ]);

            $historical = ReceiptAcceptance::query()->where('number', 'LEGACY-AC-POSTED')->sole();
            $legacyMovement = InventoryMovement::query()->findOrFail($legacyMovementId);
            $this->assertTrue($historical->order->is($order));
            $this->assertSame($postedReceiptId, $historical->sourceReceipts()->sole()->id);
            $this->assertSame('4.000', $historical->lines()->sole()->quantity);
            $this->assertSame($historical->lines()->sole()->id, $legacyMovement->receipt_acceptance_line_id);
            $this->assertSame($pendingReceiptId, $acceptance->sourceReceipts()->sole()->id);
            $this->assertSame('processed', InventoryDocument::findOrFail($pendingReceiptId)->lines()->sole()->processing_status);
            $this->assertSame('fulfilled', $order->refresh()->status);
            $this->assertSame('10.000', $balance->refresh()->quantity);
            $this->assertTrue($legacyMovement->warehouse->is($defaultWarehouse));
            $this->assertSame('4.000', $legacyMovement->quantity);
            $this->assertSame(2, InventoryMovement::query()->where('product_id', $productId)->count());
            $draftId = DB::table('inventory_documents')->insertGetId($receipt + [
                'number' => 'LEGACY-DRAFT', 'status' => 'draft',
            ]);
            $draftLineId = DB::table('inventory_document_lines')->insertGetId($receiptLine + [
                'inventory_document_id' => $draftId, 'quantity' => '1.000', 'amount' => '100',
            ]);
            DB::table('inventory_document_lines')->where('id', $postedReceiptLineId)->update(['receipt_kind' => 'gift']);
            DB::table('inventory_document_lines')->where('id', $pendingReceiptLineId)->update(['receipt_kind' => 'defer']);
            (require database_path('migrations/2026_12_02_224311_add_suggested_handling_to_inventory_document_lines.php'))->up();
            $this->assertSame('gift', DB::table('inventory_document_lines')->where('id', $postedReceiptLineId)->value('suggested_handling'));
            $this->assertSame('defer', DB::table('inventory_document_lines')->where('id', $pendingReceiptLineId)->value('suggested_handling'));
            $this->assertSame('normal', DB::table('inventory_document_lines')->where('id', $draftLineId)->value('suggested_handling'));

        } finally {
            DB::purge('legacy_acceptance');
            DB::setDefaultConnection($originalConnection);
            Schema::clearResolvedInstance('db.schema');
        }
    }
}
