<?php

namespace Tests\Feature;

use App\Models\InventoryMovement;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use App\Services\ManufacturingWorkflow;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManufacturingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-06';

    private ManufacturingWorkflow $workflow;

    private User $manager;

    private User $issuer;

    private User $warehouse;

    private Warehouse $store;

    private Warehouse $otherStore;

    private Product $part;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->workflow = app(ManufacturingWorkflow::class);
        $this->manager = $this->actor('manager');
        $this->issuer = $this->actor('material_issuer');
        $this->warehouse = $this->actor('warehouse');
        $this->store = Warehouse::create(['code' => 'FACTORY-A', 'name' => '材料一倉']);
        $this->otherStore = Warehouse::create(['code' => 'FACTORY-B', 'name' => '材料二倉']);
        $this->part = Product::create(['sku' => 'PART-A', 'name' => '測試子件', 'unit' => '個']);
    }

    public function test_recipe_is_multiplied_and_manufacturing_order_preserves_its_snapshot(): void
    {
        $product = $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'FINISHED-A', 'name' => '製作產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => '2.125']]);
        $order = $this->workflow->saveManufacturingOrder($this->manager, $product->id, self::DATE, '10');
        $this->assertMatchesRegularExpression('/^MO-\d{14}$/', $order->number);
        $this->assertSame('21.250', $order->lines()->sole()->quantity);
        $this->assertSame('測試子件', $order->lines()->sole()->product_name);
        $this->workflow->confirmManufacturingOrder($this->manager, $order);
        $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'FINISHED-A', 'name' => '修改產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => '9']], $product);
        $this->part->update(['name' => '修改子件']);
        $this->assertSame('製作產品', $order->fresh()->production_name);
        $this->assertSame('測試子件', $order->lines()->sole()->product_name);
        $this->assertSame('21.250', $order->lines()->sole()->quantity);
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_issue_without_manufacturing_order_posts_all_warehouses_once(): void
    {
        $this->opening($this->part, $this->store, '20');
        $this->opening($this->part, $this->otherStore, '10');
        $issue = $this->draft([
            $this->line('7', $this->store), $this->line('4', $this->otherStore),
        ]);
        $this->assertMatchesRegularExpression('/^MI-\d{14}$/', $issue->number);
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->assertSame('20.000', $this->stock($this->store));
        $this->assertSame('submitted', $issue->fresh()->status);
        $this->workflow->confirmMaterialDocument($this->warehouse, $issue);
        $this->workflow->confirmMaterialDocument($this->warehouse, $issue);
        $this->assertSame('posted', $issue->fresh()->status);
        $this->assertSame('13.000', $this->stock($this->store));
        $this->assertSame('6.000', $this->stock($this->otherStore));
        $this->assertSame(['-7.000', '-4.000'], InventoryMovement::whereNotNull('material_document_line_id')->orderBy('id')->pluck('quantity')->all());
    }

    public function test_manufacturing_order_is_a_reference_and_allows_extra_parts_and_overissue(): void
    {
        $order = $this->confirmedOrder('2', '5');
        $extra = Product::create(['sku' => 'EXTRA', 'name' => '追加子件', 'unit' => '個']);
        $this->opening($this->part, $this->store, '30');
        $this->opening($extra, $this->store, '20');
        $issue = $this->draft([
            $this->line('15'),
            ['product_id' => $extra->id, 'warehouse_id' => $this->store->id, 'quantity' => '3'],
        ], $order);
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->workflow->confirmMaterialDocument($this->warehouse, $issue);
        $this->assertSame('15.000', $this->stock($this->store));
        $this->assertSame('17.000', StockBalance::where('product_id', $extra->id)->where('warehouse_id', $this->store->id)->sole()->quantity);
        $this->assertSame('10.000', $order->lines()->sole()->quantity);
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_whole_issue_fails_atomically_when_combined_lines_exceed_stock(): void
    {
        $this->opening($this->part, $this->store, '10');
        $this->opening($this->part, $this->otherStore, '20');
        $issue = $this->draft([$this->line('6'), $this->line('5'), $this->line('3', $this->otherStore)]);
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->validation(fn () => $this->workflow->confirmMaterialDocument($this->warehouse, $issue));
        $this->assertSame('submitted', $issue->fresh()->status);
        $this->assertSame('10.000', $this->stock($this->store));
        $this->assertSame('20.000', $this->stock($this->otherStore));
        $this->assertSame(0, InventoryMovement::whereNotNull('material_document_line_id')->count());
    }

    public function test_submitted_issue_cannot_be_edited_until_warehouse_returns_it(): void
    {
        $issue = $this->draft([$this->line('5')]);
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->validation(fn () => $this->workflow->saveMaterialDocument(
            $this->issuer, 'issue', self::DATE, [$this->line('3')], record: $issue,
        ));
        $this->workflow->returnForCorrection($this->warehouse, $issue, '請修改領料數量');
        $this->assertSame('returned', $issue->fresh()->status);
        $this->assertSame('請修改領料數量', $issue->fresh()->returned_reason);
        $edited = $this->workflow->saveMaterialDocument($this->issuer, 'issue', self::DATE, [$this->line('3')], record: $issue);
        $this->workflow->submitMaterialDocument($this->issuer, $edited);
        $this->assertSame('submitted', $edited->fresh()->status);
        $this->assertSame('3.000', $edited->lines()->sole()->quantity);
    }

    public function test_role_and_ownership_checks_apply_to_workflow_operations(): void
    {
        $otherIssuer = $this->actor('material_issuer');
        $issue = $this->draft([$this->line('2')]);
        $this->forbidden(fn () => $this->workflow->submitMaterialDocument($otherIssuer, $issue));
        $this->forbidden(fn () => $this->workflow->saveMaterialDocument($this->warehouse, 'issue', self::DATE, [$this->line('2')]));
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->forbidden(fn () => $this->workflow->confirmMaterialDocument($this->issuer, $issue));
        $this->forbidden(fn () => $this->workflow->returnForCorrection($otherIssuer, $issue, '其他人不可退回'));
        $this->assertSame('submitted', $issue->fresh()->status);
    }

    public function test_return_references_posted_issue_and_restores_original_warehouse_once(): void
    {
        $this->opening($this->part, $this->store, '20');
        $order = $this->confirmedOrder();
        $issue = $this->postMaterial($this->draft([$this->line('10')], $order));
        $this->workflow->closeManufacturingOrder($this->manager, $order);
        $return = $this->returnDraft($issue, '4');
        $this->assertMatchesRegularExpression('/^MR-\d{14}$/', $return->number);
        $this->assertSame($this->store->id, $return->lines()->sole()->warehouse_id);
        $this->workflow->submitMaterialDocument($this->issuer, $return);
        $this->assertSame('10.000', $this->stock($this->store));
        $this->workflow->confirmMaterialDocument($this->warehouse, $return);
        $this->workflow->confirmMaterialDocument($this->warehouse, $return);
        $this->assertSame('14.000', $this->stock($this->store));
        $this->assertSame(2, InventoryMovement::whereNotNull('material_document_line_id')->count());
        $this->assertSame('closed', $order->fresh()->status);
        $remaining = $order->fresh()->remainingLines();
        $this->assertSame([['product_id' => $this->part->id, 'quantity' => '14.000', 'warehouse_id' => null]], $remaining);
    }

    public function test_two_submitted_returns_cannot_exceed_the_original_issue_at_confirmation(): void
    {
        $this->opening($this->part, $this->store, '20');
        $issue = $this->postMaterial($this->draft([$this->line('10')]));
        $first = $this->returnDraft($issue, '7');
        $second = $this->returnDraft($issue, '7');
        $this->workflow->submitMaterialDocument($this->issuer, $first);
        $this->workflow->submitMaterialDocument($this->issuer, $second);
        $this->workflow->confirmMaterialDocument($this->warehouse, $first);
        $this->validation(fn () => $this->workflow->confirmMaterialDocument($this->warehouse, $second));
        $this->assertSame('submitted', $second->fresh()->status);
        $this->assertSame('17.000', $this->stock($this->store));
        $third = $this->returnDraft($issue, '4');
        $this->validation(fn () => $this->workflow->submitMaterialDocument($this->issuer, $third));
        $this->assertSame('draft', $third->fresh()->status);
    }

    public function test_return_cannot_reference_another_issue_line_or_change_original_warehouse(): void
    {
        $this->opening($this->part, $this->store, '30');
        $first = $this->postMaterial($this->draft([$this->line('10')]));
        $second = $this->postMaterial($this->draft([$this->line('10')]));
        $this->validation(fn () => $this->workflow->saveMaterialDocument($this->issuer, 'return', self::DATE, [[
            'issue_line_id' => $second->lines()->sole()->id, 'quantity' => '2',
        ]], returnOf: $first));
        $return = $this->workflow->saveMaterialDocument($this->issuer, 'return', self::DATE, [[
            'issue_line_id' => $first->lines()->sole()->id, 'quantity' => '2',
            'warehouse_id' => $this->otherStore->id,
        ]], returnOf: $first);
        $this->assertSame($this->store->id, $return->lines()->sole()->warehouse_id);
        $this->assertSame($this->part->id, $return->lines()->sole()->product_id);
    }

    public function test_manufacturing_order_cannot_close_with_pending_issue_or_be_voided_after_posting(): void
    {
        $this->opening($this->part, $this->store, '20');
        $order = $this->confirmedOrder();
        $issue = $this->draft([$this->line('3')], $order);
        $this->workflow->submitMaterialDocument($this->issuer, $issue);
        $this->validation(fn () => $this->workflow->closeManufacturingOrder($this->manager, $order));
        $this->workflow->confirmMaterialDocument($this->warehouse, $issue);
        $this->validation(fn () => $this->workflow->voidManufacturingOrder($this->manager, $order));
        $this->workflow->closeManufacturingOrder($this->manager, $order);
        $this->validation(fn () => $this->draft([$this->line('1')], $order));
        $this->assertSame('closed', $order->fresh()->status);
    }

    public function test_revising_confirmed_manufacturing_order_keeps_the_existing_issue_history(): void
    {
        $order = $this->confirmedOrder('2', '5');
        $this->opening($this->part, $this->store, '20');
        $issue = $this->postMaterial($this->draft([$this->line('4')], $order));
        $this->workflow->reviseManufacturingOrder($this->manager, $order, [
            ['product_id' => $this->part->id, 'quantity' => '15'],
        ], '追加產線需求');
        $this->assertSame('15.000', $order->lines()->sole()->quantity);
        $this->assertSame('4.000', $issue->lines()->sole()->quantity);
        $this->assertSame('16.000', $this->stock($this->store));
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->manager->id]);
    }

    public function test_draft_date_and_quantity_edits_preserve_stored_product_and_custom_material_snapshots(): void
    {
        $extra = Product::create(['sku' => 'SNAPSHOT-EXTRA', 'name' => '原追加子件名稱', 'unit' => '個']);
        $product = $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'SNAPSHOT-PRODUCTION', 'name' => '原製作產品名稱', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => '2']]);
        $order = $this->workflow->saveManufacturingOrder($this->manager, $product->id, self::DATE, '10', lines: [
            ['product_id' => $this->part->id, 'quantity' => '25'],
            ['product_id' => $extra->id, 'quantity' => '3'],
        ]);
        $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'RENAMED-PRODUCTION', 'name' => '新版製作產品名稱', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => '9']], $product);
        $this->part->update(['sku' => 'RENAMED-PART', 'name' => '新版子件名稱']);
        $extra->update(['name' => '新版追加子件名稱']);
        $dated = $this->workflow->saveManufacturingOrder($this->manager, $product->id, '2026-12-07', '10', $order);
        $this->assertSame('2026-12-07', $dated->document_date->toDateString());
        $this->assertSame('SNAPSHOT-PRODUCTION', $dated->production_code);
        $this->assertSame('原製作產品名稱', $dated->production_name);
        $this->assertSame('件', $dated->production_unit);
        $this->assertSame([
            $this->part->id => '25.000', $extra->id => '3.000',
        ], $dated->lines()->pluck('quantity', 'product_id')->all());
        $scaled = $this->workflow->saveManufacturingOrder($this->manager, $product->id, '2026-12-07', '20', $dated);
        $this->assertSame([
            $this->part->id => '50.000', $extra->id => '6.000',
        ], $scaled->lines()->pluck('quantity', 'product_id')->all());
        $this->assertSame('SNAPSHOT-PRODUCTION', $scaled->production_code);
        $this->assertSame('原製作產品名稱', $scaled->production_name);
        $this->assertSame('件', $scaled->production_unit);
        $this->assertSame([
            $this->part->id => '測試子件', $extra->id => '原追加子件名稱',
        ], $scaled->lines()->pluck('product_name', 'product_id')->all());
        $this->assertSame('PART-A', $scaled->lines()->where('product_id', $this->part->id)->sole()->product_sku);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    private function actor(string $role): User
    {
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::where('key', $role)->sole());

        return $actor->refresh();
    }

    private function confirmedOrder(string $perUnit = '2', string $quantity = '10'): ManufacturingOrder
    {
        $product = $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'PROD-'.fake()->unique()->numerify('#####'), 'name' => '製令測試產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => $perUnit]]);
        $order = $this->workflow->saveManufacturingOrder($this->manager, $product->id, self::DATE, $quantity);

        return $this->workflow->confirmManufacturingOrder($this->manager, $order);
    }

    private function line(string $quantity, ?Warehouse $store = null): array
    {
        return ['product_id' => $this->part->id, 'warehouse_id' => ($store ?? $this->store)->id, 'quantity' => $quantity];
    }

    private function draft(array $lines, ?ManufacturingOrder $order = null): MaterialDocument
    {
        return $this->workflow->saveMaterialDocument($this->issuer, 'issue', self::DATE, $lines, $order);
    }

    private function postMaterial(MaterialDocument $document): MaterialDocument
    {
        $this->workflow->submitMaterialDocument($this->issuer, $document);

        return $this->workflow->confirmMaterialDocument($this->warehouse, $document);
    }

    private function returnDraft(MaterialDocument $issue, string $quantity): MaterialDocument
    {
        return $this->workflow->saveMaterialDocument($this->issuer, 'return', self::DATE, [[
            'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => $quantity,
        ]], returnOf: $issue);
    }

    private function opening(Product $part, Warehouse $store, string $quantity): void
    {
        $inventory = app(InventoryWorkflow::class);
        $opening = $inventory->saveDraft($this->manager, 'opening', self::DATE, [[
            'product_id' => $part->id, 'quantity' => $quantity,
        ]], warehouseId: $store->id);
        $inventory->post($this->manager, $opening);
    }

    private function stock(Warehouse $store): string
    {
        return StockBalance::where('product_id', $this->part->id)->where('warehouse_id', $store->id)->sole()->quantity;
    }

    private function validation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the invalid workflow operation to be blocked.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the workflow permission check to reject this actor.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }
}
