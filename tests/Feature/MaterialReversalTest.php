<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryReports;
use App\Filament\Resources\MaterialDocuments\Pages\ViewMaterialDocument;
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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class MaterialReversalTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-07';

    private ManufacturingWorkflow $workflow;

    private User $manager;

    private User $issuer;

    private User $warehouse;

    private Product $part;

    private Warehouse $store;

    private Warehouse $otherStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->workflow = app(ManufacturingWorkflow::class);
        $this->manager = $this->actor('manager');
        $this->issuer = $this->actor('material_issuer');
        $this->warehouse = $this->actor('warehouse');
        $this->store = Warehouse::create(['code' => 'REVERSE-A', 'name' => '沖銷一倉']);
        $this->otherStore = Warehouse::create(['code' => 'REVERSE-B', 'name' => '沖銷二倉']);
        $this->part = Product::create(['sku' => 'REVERSE-PART', 'name' => '沖銷子件', 'unit' => '個']);
    }

    public function test_whole_issue_reversal_restores_multiple_warehouses_once_with_original_movement_links(): void
    {
        $this->opening($this->store, '20');
        $this->opening($this->otherStore, '10');
        $issue = $this->issue([$this->line('7'), $this->line('4', $this->otherStore)]);
        $originals = InventoryMovement::whereIn('material_document_line_id', $issue->lines->modelKeys())->orderBy('id')->get();
        $this->workflow->reverseMaterialDocument($this->manager, $issue, '更正整張領料');
        $this->workflow->reverseMaterialDocument($this->manager, $issue, '重試沖銷');
        $reversed = $issue->fresh();
        $this->assertSame('reversed', $reversed->status);
        $this->assertSame('更正整張領料', $reversed->reversal_reason);
        $this->assertSame($this->manager->id, $reversed->reversed_by);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertSame('20.000', $this->stock($this->store));
        $this->assertSame('10.000', $this->stock($this->otherStore));
        $compensations = InventoryMovement::whereIn('reversal_of_id', $originals->modelKeys())->orderBy('id')->get();
        $this->assertSame(['7.000', '4.000'], $compensations->pluck('quantity')->all());
        $this->assertSame($originals->modelKeys(), $compensations->pluck('reversal_of_id')->all());
        $this->assertSame([null, null], $compensations->pluck('material_document_line_id')->all());
        $this->assertDatabaseCount('material_documents', 1);
        $this->blocked(fn () => $this->workflow->confirmMaterialDocument($this->warehouse, $issue));
        $this->assertSame(2, $compensations->count());
    }

    public function test_only_manager_may_reverse_and_drafts_and_blank_reasons_are_rejected(): void
    {
        $this->opening($this->store, '20');
        $issue = $this->issue([$this->line('5')]);
        foreach ([$this->issuer, $this->warehouse] as $actor) {
            try {
                $this->workflow->reverseMaterialDocument($actor, $issue, '無權限沖銷');
                $this->fail('Only the manager role may reverse material postings.');
            } catch (AuthorizationException) {
                $this->assertSame('posted', $issue->fresh()->status);
            }
        }
        $this->blocked(fn () => $this->workflow->reverseMaterialDocument($this->manager, $issue, ''));
        $draft = $this->workflow->saveMaterialDocument($this->issuer, 'issue', self::DATE, [$this->line('1')]);
        $this->blocked(fn () => $this->workflow->reverseMaterialDocument($this->manager, $draft, '草稿不可沖銷'));
        $this->assertSame('15.000', $this->stock($this->store));
        $this->assertSame(0, InventoryMovement::whereNotNull('reversal_of_id')->count());
    }

    public function test_effective_return_blocks_issue_reversal_until_return_is_reversed(): void
    {
        $this->opening($this->store, '20');
        $issue = $this->issue([$this->line('10')]);
        $return = $this->returnDocument($issue, '4');
        $this->blocked(fn () => $this->workflow->reverseMaterialDocument($this->manager, $issue, '須先撤回退料'));
        $this->assertSame('14.000', $this->stock($this->store));
        $this->assertSame('posted', $issue->fresh()->status);
        $this->workflow->reverseMaterialDocument($this->manager, $return, '退料登錄錯誤');
        $this->workflow->reverseMaterialDocument($this->manager, $return, '重試');
        $this->assertSame('10.000', $this->stock($this->store));
        $this->assertSame('10.000', $issue->fresh()->returnableLines()[0]['quantity']);
        $this->workflow->reverseMaterialDocument($this->manager, $issue, '重新領料');
        $this->assertSame('20.000', $this->stock($this->store));
        $this->assertSame(2, InventoryMovement::whereNotNull('reversal_of_id')->count());
    }

    public function test_return_reversal_is_atomic_when_one_warehouse_lacks_stock(): void
    {
        $this->opening($this->store, '10');
        $this->opening($this->otherStore, '10');
        $issue = $this->issue([$this->line('10'), $this->line('10', $this->otherStore)]);
        $return = $this->workflow->saveMaterialDocument($this->issuer, 'return', self::DATE, $issue->lines->map(fn ($line): array => [
            'issue_line_id' => $line->id, 'quantity' => '4',
        ])->all(), returnOf: $issue);
        $this->postMaterial($return);
        $this->issue([$this->line('3', $this->otherStore)]);
        $this->blocked(fn () => $this->workflow->reverseMaterialDocument($this->manager, $return, '整張沖銷須同時成功'));
        $this->assertSame('posted', $return->fresh()->status);
        $this->assertNull($return->fresh()->reversed_at);
        $this->assertSame('4.000', $this->stock($this->store));
        $this->assertSame('1.000', $this->stock($this->otherStore));
        $this->assertSame(0, InventoryMovement::whereNotNull('reversal_of_id')->count());
    }

    public function test_pending_return_cannot_post_after_original_issue_was_reversed(): void
    {
        $this->opening($this->store, '20');
        $issue = $this->issue([$this->line('10')]);
        $return = $this->returnDocument($issue, '4', false);
        $this->workflow->reverseMaterialDocument($this->manager, $issue, '原領料單錯誤');
        $this->blocked(fn () => $this->workflow->confirmMaterialDocument($this->warehouse, $return));
        $this->assertSame('submitted', $return->fresh()->status);
        $this->assertSame('20.000', $this->stock($this->store));
        $this->workflow->returnForCorrection($this->warehouse, $return, '原領料已沖銷，取消此退料');
        $this->workflow->voidMaterialDocument($this->issuer, $return, '取消無效退料');
        $this->assertSame('void', $return->fresh()->status);
    }

    public function test_reversing_closed_manufacturing_materials_restores_net_quantities_without_reopening_order(): void
    {
        $this->opening($this->store, '20');
        $product = $this->workflow->saveProductionProduct($this->manager, [
            'code' => 'REVERSE-PRODUCTION', 'name' => '沖銷製令產品', 'unit' => '件', 'is_active' => true,
        ], [['product_id' => $this->part->id, 'quantity' => '2']]);
        $order = $this->workflow->confirmManufacturingOrder($this->manager,
            $this->workflow->saveManufacturingOrder($this->manager, $product->id, self::DATE, '10'));
        $issue = $this->issue([$this->line('10')], $order);
        $return = $this->returnDocument($issue, '4');
        $this->workflow->closeManufacturingOrder($this->manager, $order);
        $this->assertSame('14.000', $order->fresh()->remainingLines()[0]['quantity']);
        $this->workflow->reverseMaterialDocument($this->manager, $return, '退料更正');
        $this->assertSame('10.000', $order->fresh()->remainingLines()[0]['quantity']);
        $this->workflow->reverseMaterialDocument($this->manager, $issue, '領料更正');
        $this->assertSame('20.000', $order->fresh()->remainingLines()[0]['quantity']);
        $this->assertSame('closed', $order->fresh()->status);
    }

    public function test_manager_reversal_action_and_reports_keep_auditable_movement_history(): void
    {
        $this->opening($this->store, '20');
        $issue = $this->issue([$this->line('5')]);
        $this->actingAs($this->warehouse);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])->assertActionHidden('reverse');
        $this->actingAs($this->manager);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertActionVisible('reverse')->callAction('reverse', data: ['reason' => '畫面沖銷測試'])
            ->assertHasNoActionErrors();
        $this->assertSame('reversed', $issue->fresh()->status);
        Livewire::test(ViewMaterialDocument::class, ['record' => $issue->id])
            ->assertSee('畫面沖銷測試')->assertActionHidden('reverse')->assertActionHidden('confirm');
        $this->actingAs($this->warehouse);
        Livewire::withQueryParams(['report' => 'issue'])->test(InventoryReports::class)
            ->assertCanNotSeeTableRecords($issue->lines);
        $original = InventoryMovement::where('material_document_line_id', $issue->lines()->sole()->id)->sole();
        $compensation = InventoryMovement::where('reversal_of_id', $original->id)->sole();
        Livewire::withQueryParams(['report' => 'movements'])->test(InventoryReports::class)
            ->assertCanSeeTableRecords([$original, $compensation])->assertSee($issue->number)
            ->callAction(TestAction::make('exportCsv')->table())->assertFileDownloaded('movements.csv');
        Livewire::withQueryParams(['report' => 'stock'])->test(InventoryReports::class)
            ->assertSee('20.000');
    }

    private function actor(string $role): User
    {
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::where('key', $role)->sole());

        return $actor->refresh();
    }

    private function line(string $quantity, ?Warehouse $store = null): array
    {
        return ['product_id' => $this->part->id, 'warehouse_id' => ($store ?? $this->store)->id, 'quantity' => $quantity];
    }

    private function issue(array $lines, ?ManufacturingOrder $order = null): MaterialDocument
    {
        return $this->postMaterial($this->workflow->saveMaterialDocument($this->issuer, 'issue', self::DATE, $lines, $order));
    }

    private function postMaterial(MaterialDocument $document): MaterialDocument
    {
        $this->workflow->submitMaterialDocument($this->issuer, $document);

        return $this->workflow->confirmMaterialDocument($this->warehouse, $document);
    }

    private function returnDocument(MaterialDocument $issue, string $quantity, bool $post = true): MaterialDocument
    {
        $document = $this->workflow->saveMaterialDocument($this->issuer, 'return', self::DATE, [[
            'issue_line_id' => $issue->lines()->sole()->id, 'quantity' => $quantity,
        ]], returnOf: $issue);
        $this->workflow->submitMaterialDocument($this->issuer, $document);

        return $post ? $this->workflow->confirmMaterialDocument($this->warehouse, $document) : $document;
    }

    private function opening(Warehouse $store, string $quantity): void
    {
        $inventory = app(InventoryWorkflow::class);
        $inventory->post($this->manager, $inventory->saveDraft($this->manager, 'opening', self::DATE, [[
            'product_id' => $this->part->id, 'quantity' => $quantity,
        ]], warehouseId: $store->id));
    }

    private function stock(Warehouse $store): string
    {
        return StockBalance::where('product_id', $this->part->id)->where('warehouse_id', $store->id)->sole()->quantity;
    }

    private function blocked(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the invalid material operation to be blocked.');
        } catch (ValidationException|AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }
}
