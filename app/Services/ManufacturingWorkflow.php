<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InventoryMovement;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Models\MaterialDocumentLine;
use App\Models\Product;
use App\Models\ProductionProduct;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ManufacturingWorkflow
{
    public function saveProductionProduct(User $actor, array $data, array $lines, ?ProductionProduct $record = null): ProductionProduct
    {
        Gate::forUser($actor)->authorize($record ? 'update' : 'create', $record ?? ProductionProduct::class);
        $data = Validator::make($data, [
            'code' => ['required', 'string', 'max:100', Rule::unique('production_products')->ignore($record?->id)],
            'name' => ['required', 'string', 'max:255'], 'unit' => ['required', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
        ])->validate();
        $input = $this->validateLines($lines, distinct: true);

        return DB::transaction(function () use ($actor, $data, $input, $record): ProductionProduct {
            $product = $record === null ? new ProductionProduct : ProductionProduct::query()->lockForUpdate()->findOrFail($record->id);
            if ($product->exists && $product->unit !== $data['unit'] && $product->manufacturingOrders()->exists()) {
                DocumentValues::fail('unit', '已有製令紀錄，請保留原製作單位。');
            }
            $children = $this->activeProducts(array_column($input, 'product_id'));
            $rows = [];
            foreach ($input as $i => $line) {
                $this->child($children, $line['product_id'], $i);
                $rows[] = ['product_id' => $line['product_id'], 'quantity' => DocumentValues::quantity($line['quantity'], "lines.{$i}.quantity")];
            }
            $product->fill($data)->save();
            $product->recipeLines()->delete();
            $product->recipeLines()->createMany($rows);
            AuditLog::record($actor, 'production.recipe_saved', $product, ['code' => $product->code, 'lines' => $rows]);

            return $product->load('recipeLines.product');
        }, 5);
    }

    public function saveManufacturingOrder(User $actor, int $productionProductId, string $date, string $quantity, ?ManufacturingOrder $record = null, ?array $lines = null): ManufacturingOrder
    {
        Gate::forUser($actor)->authorize($record ? 'update' : 'create', $record ?? ManufacturingOrder::class);
        $this->date($date);
        $quantity = DocumentValues::quantity($quantity, 'quantity');

        return DB::transaction(function () use ($actor, $productionProductId, $date, $quantity, $record, $lines): ManufacturingOrder {
            $order = $record === null ? new ManufacturingOrder : ManufacturingOrder::query()->lockForUpdate()->findOrFail($record->id);
            if ($order->exists && $order->status !== 'draft') {
                DocumentValues::fail('order', '只有製令草稿可以修改。');
            }
            $production = ProductionProduct::query()->sharedLock()->find($productionProductId);
            if (! $production?->is_active) {
                DocumentValues::fail('production_product_id', '請選擇啟用中的製作產品。');
            }
            $sameProduction = $order->exists && $order->production_product_id === $productionProductId;
            $existingLines = $sameProduction ? $order->lines()->lockForUpdate()->get()->keyBy('product_id') : collect();
            if ($lines !== null) {
                $input = $lines;
            } elseif ($sameProduction) {
                $input = $existingLines->map(fn ($line): array => [
                    'product_id' => $line->product_id,
                    'quantity' => bccomp($quantity, $order->quantity, 3) === 0 ? $line->quantity
                        : bcadd(bcdiv(bcmul($line->quantity, $quantity, 6), $order->quantity, 7), '0.0005', 3),
                ])->values()->all();
            } else {
                $input = $production->recipeLines()->orderBy('id')->get()->map(fn ($line): array => [
                    'product_id' => $line->product_id,
                    'quantity' => bcadd(bcmul($line->quantity, $quantity, 7), '0.0005', 3),
                ])->all();
            }
            $rows = $this->snapshotLines($input, $existingLines);
            $order->fill(['document_date' => $date, 'production_product_id' => $production->id, 'quantity' => $quantity]);
            if (! $sameProduction) {
                $order->fill([
                    'production_code' => $production->code, 'production_name' => $production->name,
                    'production_unit' => $production->unit,
                ]);
            }
            if (! $order->exists) {
                $order->fill(['status' => 'draft', 'created_by' => $actor->id]);
                DocumentValues::saveNewDocument($order, 'manufacturing');
            } else {
                $order->save();
            }
            $order->lines()->delete();
            $order->lines()->createMany($rows);
            AuditLog::record($actor, 'manufacturing.saved', $order, ['number' => $order->number]);

            return $order->load('lines.product');
        }, 5);
    }

    public function confirmManufacturingOrder(User $actor, ManufacturingOrder $order): ManufacturingOrder
    {
        return DB::transaction(function () use ($actor, $order): ManufacturingOrder {
            $record = ManufacturingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($record->status === 'confirmed') {
                $this->manager($actor);

                return $record;
            }
            Gate::forUser($actor)->authorize('confirm', $record);
            if ($record->status !== 'draft' || ! $record->lines()->exists()) {
                DocumentValues::fail('order', '請確認含用料明細的製令草稿。');
            }
            if (! ProductionProduct::query()->whereKey($record->production_product_id)->where('is_active', true)->sharedLock()->first(['id'])) {
                DocumentValues::fail('production_product_id', '製作產品已停用。');
            }
            $this->snapshotLines($record->lines()->get()->toArray());
            $record->update(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $actor->id]);
            AuditLog::record($actor, 'manufacturing.confirmed', $record, ['number' => $record->number]);

            return $record->load('lines');
        }, 5);
    }

    public function reviseManufacturingOrder(User $actor, ManufacturingOrder $order, array $lines, string $reason): ManufacturingOrder
    {
        $reason = DocumentValues::reason($reason);

        return DB::transaction(function () use ($actor, $order, $lines, $reason): ManufacturingOrder {
            $record = ManufacturingOrder::query()->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('revise', $record);
            if ($record->status !== 'confirmed') {
                DocumentValues::fail('order', '只有已確認製令可以調整用料。');
            }
            $rows = $this->snapshotLines($lines);
            $before = $record->lines()->get()->toArray();
            $record->lines()->delete();
            $record->lines()->createMany($rows);
            $record->update(['reason' => $reason]);
            AuditLog::record($actor, 'manufacturing.revised', $record, ['number' => $record->number, 'reason' => $reason, 'before' => $before, 'after' => $rows]);

            return $record->load('lines');
        }, 5);
    }

    public function closeManufacturingOrder(User $actor, ManufacturingOrder $order): ManufacturingOrder
    {
        return DB::transaction(function () use ($actor, $order): ManufacturingOrder {
            $record = ManufacturingOrder::query()->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('close', $record);
            if ($record->status !== 'confirmed') {
                DocumentValues::fail('order', '只有已確認製令可以結案。');
            }
            if ($record->materialDocuments()->where('type', 'issue')->where('status', 'submitted')->exists()) {
                DocumentValues::fail('order', '仍有待發料申請，請先完成或退回處理。');
            }
            $record->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $actor->id]);
            AuditLog::record($actor, 'manufacturing.closed', $record, ['number' => $record->number]);

            return $record;
        }, 5);
    }

    public function voidManufacturingOrder(User $actor, ManufacturingOrder $order): ManufacturingOrder
    {
        return DB::transaction(function () use ($actor, $order): ManufacturingOrder {
            $record = ManufacturingOrder::query()->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('void', $record);
            if (! in_array($record->status, ['draft', 'confirmed'], true)
                || $record->materialDocuments()->where('type', 'issue')->whereIn('status', ['posted', 'submitted'])->exists()) {
                DocumentValues::fail('order', '已有發料或待發料申請，無法作廢製令。');
            }
            $record->update(['status' => 'void']);
            AuditLog::record($actor, 'manufacturing.voided', $record, ['number' => $record->number]);

            return $record;
        }, 5);
    }

    public function saveMaterialDocument(User $actor, string $type, string $date, array $lines, ?ManufacturingOrder $order = null, ?MaterialDocument $returnOf = null, ?MaterialDocument $record = null, ?string $reason = null): MaterialDocument
    {
        $this->date($date);
        Validator::make(['type' => $type], ['type' => ['required', 'in:issue,return']])->validate();
        $input = $this->validateLines($lines, material: true);
        Validator::make(['reason' => $reason], ['reason' => ['nullable', 'string', 'max:1000']])->validate();
        Validator::make(['lines' => $input], $type === 'issue' ? [
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.warehouse_id' => ['required', 'integer', 'min:1'],
        ] : ['lines.*.issue_line_id' => ['required', 'integer', 'min:1']])->validate();

        return DB::transaction(function () use ($actor, $type, $date, $input, $order, $returnOf, $record, $reason): MaterialDocument {
            $source = null;
            if ($type === 'return') {
                if ($returnOf === null) {
                    DocumentValues::fail('return_of_id', '請選擇原領料單。');
                }
                $source = MaterialDocument::query()->findOrFail($returnOf->id);
                Gate::forUser($actor)->authorize('view', $source);
                $this->assertIssueSource($source);
                $order = $source->manufacturingOrder;
            } elseif ($returnOf !== null) {
                DocumentValues::fail('return_of_id', '領料單不能指定退料來源。');
            }
            if ($order !== null) {
                $order = ManufacturingOrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($type === 'issue') {
                    $this->assertManufacturingSource($actor, $order);
                }
            }
            if ($source !== null) {
                $source = MaterialDocument::query()->lockForUpdate()->findOrFail($source->id);
                $this->assertIssueSource($source);
            }
            $document = $record === null ? new MaterialDocument : MaterialDocument::query()->lockForUpdate()->findOrFail($record->id);
            if ($document->exists) {
                if (! in_array($document->status, ['draft', 'returned'], true)) {
                    DocumentValues::fail('document', '只有草稿或退回的申請可以修改。');
                }
                Gate::forUser($actor)->authorize('update', $document);
                if ($document->type !== $type) {
                    DocumentValues::fail('type', '單據類型不可變更。');
                }
            } else {
                Gate::forUser($actor)->authorize('create', [MaterialDocument::class, $type]);
            }
            $rows = $this->materialRows($input, $source);
            $document->fill([
                'document_date' => $date, 'manufacturing_order_id' => $order?->id,
                'return_of_id' => $source?->id, 'reason' => $reason,
            ]);
            if (! $document->exists) {
                $document->fill(['type' => $type, 'status' => 'draft', 'created_by' => $actor->id]);
                DocumentValues::saveNewDocument($document, $type);
            } else {
                $document->save();
            }
            $document->lines()->delete();
            $document->lines()->createMany($rows);
            AuditLog::record($actor, 'material.saved', $document, ['number' => $document->number, 'type' => $type]);

            return $document->load('lines.product', 'lines.warehouse');
        }, 5);
    }

    public function submitMaterialDocument(User $actor, MaterialDocument $document): MaterialDocument
    {
        return DB::transaction(function () use ($actor, $document): MaterialDocument {
            [$record, $source, $order] = $this->lockMaterial($document);
            Gate::forUser($actor)->authorize('submit', $record);
            if (! in_array($record->status, ['draft', 'returned'], true)) {
                DocumentValues::fail('document', '只有草稿或退回的申請可以送出。');
            }
            $lines = $record->lines()->lockForUpdate()->get();
            $this->validateMaterialState($actor, $record, $source, $order, $lines);
            $record->update(['status' => 'submitted', 'submitted_at' => now(), 'returned_reason' => null]);
            AuditLog::record($actor, 'material.submitted', $record, ['number' => $record->number]);

            return $record->load('lines');
        }, 5);
    }

    public function returnForCorrection(User $actor, MaterialDocument $document, string $reason): MaterialDocument
    {
        $reason = DocumentValues::reason($reason);

        return DB::transaction(function () use ($actor, $document, $reason): MaterialDocument {
            $record = MaterialDocument::query()->lockForUpdate()->findOrFail($document->id);
            Gate::forUser($actor)->authorize('returnForCorrection', $record);
            if ($record->status !== 'submitted') {
                DocumentValues::fail('document', '只有待確認申請可以退回修改。');
            }
            $record->update(['status' => 'returned', 'returned_reason' => $reason]);
            AuditLog::record($actor, 'material.returned', $record, ['number' => $record->number, 'reason' => $reason]);

            return $record;
        }, 5);
    }

    public function confirmMaterialDocument(User $actor, MaterialDocument $document): MaterialDocument
    {
        return DB::transaction(function () use ($actor, $document): MaterialDocument {
            [$record, $source, $order] = $this->lockMaterial($document);
            if ($record->status === 'posted') {
                Gate::forUser($actor)->authorize('view', $record);
                if (! $actor->hasRole('warehouse')) {
                    throw new AuthorizationException;
                }

                return $record->load('lines');
            }
            Gate::forUser($actor)->authorize('confirm', $record);
            if ($record->status !== 'submitted') {
                DocumentValues::fail('document', '只有待確認申請可以確認。');
            }
            $lines = $record->lines()->lockForUpdate()->get();
            $this->validateMaterialState($actor, $record, $source, $order, $lines);
            $this->applyMaterialBalances($lines, $record->type === 'issue');
            $time = now();
            foreach ($lines as $line) {
                InventoryMovement::create([
                    'product_id' => $line->product_id, 'warehouse_id' => $line->warehouse_id,
                    'material_document_line_id' => $line->id,
                    'quantity' => $record->type === 'issue' ? bcsub('0', $line->quantity, 3) : $line->quantity,
                    'posted_at' => $time, 'user_id' => $actor->id,
                ]);
            }
            $record->update(['status' => 'posted', 'posted_at' => $time, 'posted_by' => $actor->id]);
            AuditLog::record($actor, 'material.posted', $record, ['number' => $record->number, 'type' => $record->type]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    public function reverseMaterialDocument(User $actor, MaterialDocument $document, string $reason): MaterialDocument
    {
        $reason = DocumentValues::reason($reason);

        return DB::transaction(function () use ($actor, $document, $reason): MaterialDocument {
            [$record] = $this->lockMaterial($document);
            Gate::forUser($actor)->authorize('reverse', $record);
            if ($record->status === 'reversed') {
                return $record->load('lines');
            }
            if ($record->status !== 'posted') {
                DocumentValues::fail('document', '只有已完成的領料單或退料單可以沖銷。');
            }
            if ($record->type === 'issue' && $record->returns()->where('status', 'posted')->lockForUpdate()->first(['id'])) {
                DocumentValues::fail('document', '此領料單已有有效退料，請先沖銷相關退料單。');
            }
            $lines = $record->lines()->orderBy('id')->lockForUpdate()->get();
            $originals = InventoryMovement::query()->whereIn('material_document_line_id', $lines->modelKeys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('material_document_line_id');
            if ($lines->isEmpty() || $originals->count() !== $lines->count()) {
                DocumentValues::fail('document', '原庫存異動不完整，無法沖銷。');
            }
            foreach ($lines as $line) {
                $movement = $originals->get($line->id);
                $expected = $record->type === 'issue' ? bcsub('0', $line->quantity, 3) : $line->quantity;
                if ($movement === null || $movement->reversal_of_id !== null
                    || $movement->warehouse_id !== $line->warehouse_id || $movement->product_id !== $line->product_id
                    || bccomp($movement->quantity, $expected, 3) !== 0) {
                    DocumentValues::fail('document', '原庫存異動與單據不符，無法沖銷。');
                }
            }
            $this->applyMaterialBalances($lines, $record->type === 'return');
            $time = now();
            foreach ($originals as $movement) {
                InventoryMovement::create([
                    'product_id' => $movement->product_id, 'warehouse_id' => $movement->warehouse_id,
                    'reversal_of_id' => $movement->id, 'quantity' => bcsub('0', $movement->quantity, 3),
                    'posted_at' => $time, 'user_id' => $actor->id,
                ]);
            }
            $record->update(['status' => 'reversed', 'reversed_at' => $time, 'reversed_by' => $actor->id, 'reversal_reason' => $reason]);
            AuditLog::record($actor, 'material.reversed', $record, ['number' => $record->number, 'type' => $record->type, 'reason' => $reason]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    private function applyMaterialBalances(Collection $lines, bool $outbound): void
    {
        foreach ($lines->groupBy('warehouse_id')->sortKeys() as $warehouseId => $group) {
            $totals = $group->groupBy('product_id')->sortKeys()->map(fn (Collection $entries): string => $entries->reduce(fn (string $sum, MaterialDocumentLine $line): string => bcadd($sum, $line->quantity, 3), '0.000'));
            StockBalance::query()->insertOrIgnore($totals->keys()->map(fn ($productId): array => ['product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => '0.000'])->all());
            $balances = StockBalance::query()->where('warehouse_id', $warehouseId)->whereIn('product_id', $totals->keys())->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            foreach ($totals as $productId => $quantity) {
                $balance = $balances->get($productId);
                $next = $outbound ? bcsub($balance->quantity, $quantity, 3) : bcadd($balance->quantity, $quantity, 3);
                if (bccomp($next, '0', 3) < 0) {
                    DocumentValues::fail('lines', '庫存不足，整張作業未異動庫存。');
                }
                if (bccomp($next, DocumentValues::MAX_QUANTITY, 3) > 0) {
                    DocumentValues::fail('lines', '庫存數量超出可儲存範圍。');
                }
                $balance->update(['quantity' => $next]);
            }
        }
    }

    public function voidMaterialDocument(User $actor, MaterialDocument $document, string $reason): MaterialDocument
    {
        $reason = DocumentValues::reason($reason);

        return DB::transaction(function () use ($actor, $document, $reason): MaterialDocument {
            $record = MaterialDocument::query()->lockForUpdate()->findOrFail($document->id);
            Gate::forUser($actor)->authorize('void', $record);
            if (! in_array($record->status, ['draft', 'returned'], true)) {
                DocumentValues::fail('document', '只有草稿或退回的申請可以作廢。');
            }
            $record->update(['status' => 'void', 'reason' => $reason]);
            AuditLog::record($actor, 'material.voided', $record, ['number' => $record->number, 'reason' => $reason]);

            return $record;
        }, 5);
    }

    private function date(string $date): void
    {
        Validator::make(['document_date' => $date], ['document_date' => ['required', 'date_format:Y-m-d']])->validate();
    }

    private function validateLines(array $lines, bool $distinct = false, bool $material = false): array
    {
        $rules = ['lines' => ['required', 'array', 'min:1'], 'lines.*' => ['required', 'array'], 'lines.*.quantity' => ['required']];
        if ($material) {
            foreach (['product_id', 'warehouse_id', 'issue_line_id'] as $field) {
                $rules['lines.*.'.$field] = ['nullable', 'integer', 'min:1'];
            }
        }
        if (! $material) {
            $rules['lines.*.product_id'] = ['required', 'integer', 'min:1'];
            if ($distinct) {
                $rules['lines.*.product_id'][] = 'distinct';
            }
        }

        return Validator::make(['lines' => array_values($lines)], $rules)->validate()['lines'];
    }

    private function activeProducts(array $ids): Collection
    {
        return Product::query()->whereIn('id', array_unique($ids))->orderBy('id')->sharedLock()->get()->keyBy('id');
    }

    private function child(Collection $products, int $id, int $index): Product
    {
        $product = $products->get($id);
        if (! $product?->is_active) {
            DocumentValues::fail("lines.{$index}.product_id", '請選擇啟用中的子件。');
        }

        return $product;
    }

    private function snapshotLines(array $lines, ?Collection $existingLines = null): array
    {
        $input = $this->validateLines($lines, distinct: true);
        $products = $this->activeProducts(array_column($input, 'product_id'));
        $rows = [];
        foreach ($input as $i => $line) {
            $product = $this->child($products, (int) $line['product_id'], $i);
            $snapshot = $existingLines?->get($product->id);
            $rows[] = [
                'product_id' => $product->id, 'product_sku' => $snapshot?->product_sku ?? $product->sku,
                'product_name' => $snapshot?->product_name ?? $product->name, 'unit' => $snapshot?->unit ?? $product->unit,
                'quantity' => DocumentValues::quantity($line['quantity'], "lines.{$i}.quantity"),
            ];
        }

        return $rows;
    }

    private function materialRows(array $input, ?MaterialDocument $source): array
    {
        $rows = [];
        $sourceLines = $source?->lines()->lockForUpdate()->get()->keyBy('id');
        $products = $this->activeProducts(array_column($input, 'product_id'));
        foreach ($input as $i => $line) {
            $quantity = DocumentValues::quantity($line['quantity'], "lines.{$i}.quantity");
            if ($source !== null) {
                $original = $sourceLines->get($line['issue_line_id'] ?? null);
                if ($original === null) {
                    DocumentValues::fail("lines.{$i}.issue_line_id", '請選擇原領料單明細。');
                }
                $this->warehouse($original->warehouse_id, "lines.{$i}.warehouse_id");
                $rows[] = ['product_id' => $original->product_id, 'warehouse_id' => $original->warehouse_id, 'issue_line_id' => $original->id, 'product_sku' => $original->product_sku, 'product_name' => $original->product_name, 'unit' => $original->unit, 'quantity' => $quantity];
            } else {
                $product = $this->child($products, (int) $line['product_id'], $i);
                $this->warehouse((int) $line['warehouse_id'], "lines.{$i}.warehouse_id");
                $rows[] = ['product_id' => $product->id, 'warehouse_id' => $line['warehouse_id'], 'issue_line_id' => null, 'product_sku' => $product->sku, 'product_name' => $product->name, 'unit' => $product->unit, 'quantity' => $quantity];
            }
        }

        return $rows;
    }

    private function warehouse(?int $id, string $field): void
    {
        if ($id === null || ! Warehouse::query()->whereKey($id)->where('is_active', true)->sharedLock()->first(['id'])) {
            DocumentValues::fail($field, '請選擇啟用中的倉庫。');
        }
    }

    private function assertManufacturingSource(User $actor, ManufacturingOrder $order): void
    {
        Gate::forUser($actor)->authorize('view', $order);
        if ($order->status !== 'confirmed') {
            DocumentValues::fail('manufacturing_order_id', '請選擇已確認且未結案的製令。');
        }
    }

    private function assertIssueSource(MaterialDocument $source): void
    {
        if ($source->type !== 'issue' || $source->status !== 'posted') {
            DocumentValues::fail('return_of_id', '退料必須引用已發料的領料單。');
        }
    }

    private function lockMaterial(MaterialDocument $document): array
    {
        $current = MaterialDocument::query()->findOrFail($document->id);
        $order = $current->manufacturing_order_id === null ? null : ManufacturingOrder::query()->lockForUpdate()->findOrFail($current->manufacturing_order_id);
        $source = $current->return_of_id === null ? null : MaterialDocument::query()->lockForUpdate()->findOrFail($current->return_of_id);
        $record = MaterialDocument::query()->lockForUpdate()->findOrFail($current->id);
        if ($record->manufacturing_order_id !== $current->manufacturing_order_id || $record->return_of_id !== $current->return_of_id) {
            DocumentValues::fail('document', '單據已被修改，請重新載入後操作。');
        }

        return [$record, $source, $order];
    }

    private function validateMaterialState(User $actor, MaterialDocument $record, ?MaterialDocument $source, ?ManufacturingOrder $order, Collection $lines): void
    {
        if ($lines->isEmpty()) {
            DocumentValues::fail('lines', '請新增至少一筆明細。');
        }
        if ($record->type === 'issue') {
            if ($order !== null) {
                $this->assertManufacturingSource($actor, $order);
            }
            $products = $this->activeProducts($lines->pluck('product_id')->all());
            foreach ($lines as $i => $line) {
                $this->child($products, $line->product_id, $i);
                $this->warehouse($line->warehouse_id, "lines.{$i}.warehouse_id");
                DocumentValues::quantity($line->quantity, "lines.{$i}.quantity");
            }

            return;
        }
        if ($source === null) {
            DocumentValues::fail('return_of_id', '退料必須引用原領料單。');
        }
        Gate::forUser($actor)->authorize('view', $source);
        $this->assertIssueSource($source);
        $originals = $source->lines()->lockForUpdate()->get()->keyBy('id');
        foreach ($lines->groupBy('issue_line_id') as $id => $entries) {
            $original = $originals->get($id);
            if ($original === null) {
                DocumentValues::fail('lines', '退料明細與原領料單不符。');
            }
            $quantity = '0.000';
            foreach ($entries as $line) {
                if ($line->product_id !== $original->product_id || $line->warehouse_id !== $original->warehouse_id) {
                    DocumentValues::fail('lines', '退料子件及倉庫須與原領料明細相同。');
                }
                $this->warehouse($line->warehouse_id, 'lines');
                $quantity = bcadd($quantity, DocumentValues::quantity($line->quantity, 'lines'), 3);
            }
            $returned = MaterialDocumentLine::query()
                ->join('material_documents', 'material_documents.id', '=', 'material_document_lines.material_document_id')
                ->where('material_document_lines.issue_line_id', $original->id)
                ->where('material_documents.type', 'return')->where('material_documents.status', 'posted')
                ->lockForUpdate()->get(['material_document_lines.quantity'])
                ->reduce(fn (string $total, MaterialDocumentLine $line): string => bcadd($total, $line->quantity, 3), '0.000');
            $available = bcsub($original->quantity, (string) $returned, 3);
            if (bccomp($quantity, $available, 3) > 0) {
                DocumentValues::fail('lines', "品號 {$original->product_sku} 可退數量為 {$available}。");
            }
        }
    }

    private function manager(User $actor): void
    {
        if (! $actor->hasRole('manager')) {
            throw new AuthorizationException;
        }
    }
}
