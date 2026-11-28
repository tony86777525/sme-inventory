<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\ReceiptAcceptance;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class InventoryWorkflow
{
    /**
     * @param  array<array{order_line_id?: int, product_id?: int, quantity: string}>  $lines
     */
    public function saveDraft(
        User $actor,
        string $type,
        string $date,
        array $lines,
        ?Order $order = null,
        ?string $reason = null,
        ?InventoryDocument $document = null,
        ?int $warehouseId = null,
    ): InventoryDocument {
        $fulfillment = in_array($type, ['receipt', 'shipment'], true);
        $idField = $fulfillment ? 'order_line_id' : 'product_id';
        $input = Validator::make(
            ['type' => $type, 'date' => $date, 'lines' => array_values($lines)],
            [
                'type' => ['required', 'in:receipt,shipment,opening,adjustment'],
                'date' => ['required', 'date_format:Y-m-d'],
                'lines' => ['required', 'array', 'min:1'],
                "lines.*.{$idField}" => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required'],
            ],
        )->validate();

        return DB::transaction(function () use ($actor, $type, $date, $input, $order, $reason, $document, $fulfillment, $warehouseId): InventoryDocument {
            if ($document === null) {
                Gate::forUser($actor)->authorize('create', [InventoryDocument::class, $type]);
                $record = new InventoryDocument;
                $source = $order === null ? null : $this->lockOrder($order->getKey());
            } else {
                [$record, $source] = $this->lockDocumentAndOrder($document);
                Gate::forUser($actor)->authorize('update', $record);

                if ($record->status !== 'draft' || $record->type !== $type || $record->order_id !== $order?->getKey()) {
                    DocumentValues::fail('document', '只有草稿可以修改，單據類型與來源訂單無法變更。');
                }
            }

            if ($fulfillment) {
                $this->assertSourceAvailable($source, $type);
                $lines = $this->draftFulfillmentLines($source, $input['lines']);
            } else {
                if ($source !== null) {
                    DocumentValues::fail('order', '期初和調整單據不能指定來源訂單。');
                }

                $reason = $type === 'adjustment' ? DocumentValues::reason($reason) : $reason;
                $lines = $this->draftStockLines($type, $input['lines']);
            }

            $warehouseId ??= $record->warehouse_id ?? Warehouse::defaultId();
            $this->assertActiveWarehouse($warehouseId);

            $record->fill([
                'document_date' => $date,
                'reason' => $reason,
                'warehouse_id' => $warehouseId,
            ]);

            if (! $record->exists) {
                $record->fill([
                    'number' => DocumentValues::number($type),
                    'status' => 'draft',
                    'type' => $type,
                    'order_id' => $source?->id,
                    'created_by' => $actor->id,
                ]);
            }

            $record->save();
            $record->lines()->delete();
            $record->lines()->createMany($lines);

            return $record->load('lines');
        }, 5);
    }

    public function void(User $actor, InventoryDocument $document, string $reason): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document, $reason): InventoryDocument {
            [$record] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('void', $record);

            if ($record->status === 'void') {
                return $record;
            }

            if (! $record->canBeVoided()) {
                DocumentValues::fail('document', '只有草稿或待驗收收料單可以作廢。');
            }

            $reason = DocumentValues::reason($reason);
            $record->update(['status' => 'void']);
            AuditLog::record($actor, 'inventory.voided', $record, [
                'number' => $record->number,
                'reason' => $reason,
            ]);

            return $record;
        }, 5);
    }

    public function confirmReceipt(User $actor, InventoryDocument $document): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('confirmReceipt', $record);

            if ($record->status === InventoryDocument::PENDING_POST) {
                return $record;
            }

            $lines = $record->lines()->lockForUpdate()->get();
            if ($record->status !== 'draft' || $lines->isEmpty()) {
                DocumentValues::fail('document', '只有具備品項的收料草稿可以確認。');
            }

            $this->assertSourceAvailable($order, 'receipt');
            $this->assertActiveWarehouse($record->warehouse_id);
            $pendingLines = $this->lockPendingReceipts($order)->flatMap(fn (InventoryDocument $receipt) => $receipt->lines);
            $this->verifyFulfillment($pendingLines->concat($lines), $this->lockOrderLines($order));

            $record->update(['status' => InventoryDocument::PENDING_POST]);
            AuditLog::record($actor, 'inventory.receipt_confirmed', $record, ['number' => $record->number]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    public function post(User $actor, InventoryDocument $document): InventoryDocument
    {
        return $this->postDocument($actor, $document);
    }

    public function previewPurchaseAcceptance(User $actor, Order $order): array
    {
        Gate::forUser($actor)->authorize('create', ReceiptAcceptance::class);

        return DB::transaction(function () use ($order): array {
            $record = $this->lockOrder($order->getKey());
            $this->assertSourceAvailable($record, 'receipt');

            return $this->purchaseComparison($this->lockOrderLines($record), $this->lockPendingReceipts($record));
        }, 5);
    }

    public function acceptPurchase(User $actor, Order $order, string $reviewedComparison): ReceiptAcceptance
    {
        Gate::forUser($actor)->authorize('create', ReceiptAcceptance::class);

        return DB::transaction(function () use ($actor, $order, $reviewedComparison): ReceiptAcceptance {
            $record = $this->lockOrder($order->getKey());
            $existing = ReceiptAcceptance::query()->where('order_id', $record->id)
                ->where('review_fingerprint', $reviewedComparison)->whereNull('reversed_at')
                ->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            $this->assertSourceAvailable($record, 'receipt');
            $orderLines = $this->lockOrderLines($record);
            $receipts = $this->lockPendingReceipts($record);
            $comparison = $this->purchaseComparison($orderLines, $receipts);
            if ($reviewedComparison !== ReceiptAcceptance::comparisonFingerprint($comparison)) {
                DocumentValues::fail('document', '採購單、收料單或倉別已變更，請重新核對後確認驗收。');
            }
            if ($receipts->isEmpty()) {
                DocumentValues::fail('document', '請先由倉管確認收料單。');
            }

            $lines = $receipts->flatMap(fn (InventoryDocument $receipt) => $receipt->lines);
            $fulfilled = $this->verifyFulfillment($lines, $orderLines);
            if (collect($comparison['items'])->contains(fn (array $item): bool => bccomp($item['outstanding'], '0', 3) !== 0)) {
                DocumentValues::fail('document', '所有品項收齊後才能驗收入庫，請補收或由採購調減訂購量。');
            }

            $postedAt = now();
            $acceptance = ReceiptAcceptance::query()->create([
                'number' => 'AC-'.Str::ulid(),
                'order_id' => $record->id,
                'created_by' => $actor->id,
                'accepted_by' => $actor->id,
                'accepted_at' => $postedAt,
                'comparison' => $comparison,
                'review_fingerprint' => $reviewedComparison,
            ]);

            foreach ($receipts->groupBy('warehouse_id')->sortKeys() as $warehouseId => $batches) {
                $this->assertActiveWarehouse($warehouseId);
                $warehouseLines = $batches->flatMap(fn (InventoryDocument $receipt) => $receipt->lines);
                $deltas = [];
                foreach ($warehouseLines as $line) {
                    $this->assertPostableLine($line, 'receipt', $fulfilled);
                    $deltas[$line->id] = $line->quantity;
                }

                $this->updateBalances($warehouseLines, $warehouseId, $deltas);

                foreach ($batches as $receipt) {
                    $receipt->acceptance()->associate($acceptance);
                    $this->writePosting($actor, $receipt, $receipt->lines, $deltas, $postedAt);
                }
            }

            $this->recordFulfillment($record, $orderLines, $fulfilled);
            AuditLog::record($actor, 'inventory.acceptance_completed', $acceptance, [
                'number' => $acceptance->number,
                'order_number' => $record->number,
                'receipt_numbers' => $receipts->pluck('number')->all(),
            ]);

            return $acceptance;
        }, 5);
    }

    public function reverseAcceptance(User $actor, ReceiptAcceptance $acceptance, string $reason): ReceiptAcceptance
    {
        Gate::forUser($actor)->authorize('reverse', $acceptance);

        return DB::transaction(function () use ($actor, $acceptance, $reason): ReceiptAcceptance {
            $this->lockOrder($acceptance->order_id);
            $record = ReceiptAcceptance::query()->lockForUpdate()->findOrFail($acceptance->id);
            if ($record->reversed_at !== null) {
                return $record;
            }

            $reason = DocumentValues::reason($reason);
            $receipts = $record->receipts()
                ->with(['lines' => fn ($query) => $query->lockForUpdate()])
                ->orderBy('warehouse_id')->orderBy('id')->lockForUpdate()->get();
            if ($receipts->isEmpty() || $receipts->contains(fn (InventoryDocument $receipt): bool => $receipt->status !== 'posted')) {
                DocumentValues::fail('document', '驗收單的入庫記錄不完整，無法沖銷。');
            }

            foreach ($receipts->groupBy('warehouse_id')->sortKeys() as $warehouseId => $batches) {
                $this->lockBalances($batches->flatMap(fn (InventoryDocument $receipt) => $receipt->lines), $warehouseId);
            }

            foreach ($receipts as $receipt) {
                $this->reverseDocument($actor, $receipt, $reason, grouped: true);
            }

            $record->update(['reversed_at' => now()]);
            AuditLog::record($actor, 'inventory.acceptance_reversed', $record, [
                'number' => $record->number,
                'reason' => $reason,
            ]);

            return $record;
        }, 5);
    }

    private function lockPendingReceipts(Order $order): Collection
    {
        return $order->inventoryDocuments()->where('type', 'receipt')
            ->where('status', InventoryDocument::PENDING_POST)
            ->with(['lines' => fn ($query) => $query->lockForUpdate(), 'warehouse'])
            ->orderBy('id')->lockForUpdate()->get();
    }

    private function purchaseComparison(Collection $orderLines, Collection $receipts): array
    {
        $received = [];
        $batches = [];
        foreach ($receipts as $receipt) {
            $batches[] = [
                'id' => $receipt->id,
                'number' => $receipt->number,
                'warehouse_id' => $receipt->warehouse_id,
                'warehouse' => $receipt->warehouse->name,
                'lines' => $receipt->lines->map(function (InventoryDocumentLine $line) use (&$received): array {
                    $lineId = $line->order_line_id;
                    $received[$lineId] = bcadd($received[$lineId] ?? '0', $line->quantity, 3);

                    return [
                        'id' => $line->id,
                        'order_line_id' => $lineId,
                        'product' => $line->product_sku.' '.$line->product_name,
                        'unit' => $line->unit,
                        'quantity' => $line->quantity,
                    ];
                })->all(),
            ];
        }

        return [
            'items' => $orderLines->map(fn (OrderLine $line): array => [
                'id' => $line->id,
                'product' => $line->product_sku.' '.$line->product_name,
                'unit' => $line->unit,
                'ordered' => $line->quantity,
                'processed' => $line->processed_quantity,
                'received' => $received[$line->id] ?? '0.000',
                'outstanding' => bcsub($line->remaining_quantity, $received[$line->id] ?? '0.000', 3),
            ])->values()->all(),
            'receipts' => $batches,
        ];
    }

    private function postDocument(User $actor, InventoryDocument $document): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('post', $record);

            if ($record->type === 'receipt') {
                DocumentValues::fail('document', '請由採購在「採購 → 驗收單」完成整單驗收入庫。');
            }
            if (in_array($record->status, ['posted', 'reversed'], true)) {
                return $record->setRelation('lines', $record->lines()->lockForUpdate()->get());
            }

            $lines = $record->lines()->lockForUpdate()->get();
            if (! $record->readyToPost() || $lines->isEmpty()) {
                DocumentValues::fail('document', '過帳需要至少一筆品項的草稿單據。');
            }

            $orderLines = collect();
            $fulfilled = [];
            if ($record->type === 'shipment') {
                $this->assertSourceAvailable($order, 'shipment');
                $orderLines = $this->lockOrderLines($order);
                $fulfilled = $this->verifyFulfillment($lines, $orderLines);
            } elseif ($order !== null || ! in_array($record->type, ['opening', 'adjustment'], true)) {
                DocumentValues::fail('document', '單據類型與來源不符。');
            }

            $this->assertActiveWarehouse($record->warehouse_id);
            $deltas = [];
            foreach ($lines as $line) {
                $this->assertPostableLine($line, $record->type, $fulfilled);
                $deltas[$line->id] = $record->type === 'shipment' ? bcsub('0', $line->quantity, 3) : $line->quantity;
            }

            $balances = $this->lockBalances($lines, $record->warehouse_id);
            if ($record->type === 'opening') {
                $this->assertOpeningAllowed($lines, $record->warehouse_id);
            }
            $this->updateBalances($lines, $record->warehouse_id, $deltas, $balances);
            $this->writePosting($actor, $record, $lines, $deltas, now());

            if ($order !== null) {
                $this->recordFulfillment($order, $orderLines, $fulfilled);
            }

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    private function assertActiveWarehouse(int $warehouseId): void
    {
        if (Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->sharedLock()->first(['id']) === null) {
            DocumentValues::fail('warehouse_id', '請指定已啟用的倉別。');
        }
    }

    private function updateBalances(Collection $lines, int $warehouseId, array $deltas, ?Collection $balances = null): void
    {
        $balances ??= $this->lockBalances($lines, $warehouseId);

        foreach ($this->calculateBalances($lines, $balances, $deltas) as $productId => $quantity) {
            $balances[$productId]->update(['quantity' => $quantity]);
        }
    }

    private function writePosting(User $actor, InventoryDocument $record, Collection $lines, array $deltas, Carbon $postedAt): void
    {
        foreach ($lines as $line) {
            $line->movement()->create([
                'product_id' => $line->product_id,
                'warehouse_id' => $record->warehouse_id,
                'quantity' => $deltas[$line->id],
                'posted_at' => $postedAt,
                'user_id' => $actor->id,
            ]);
        }

        $record->update([
            'status' => 'posted',
            'posted_at' => $postedAt,
            'posted_by' => $actor->id,
        ]);
        AuditLog::record($actor, 'inventory.posted', $record, [
            'number' => $record->number,
            'type' => $record->type,
        ]);
    }

    public function reverse(User $actor, InventoryDocument $document, string $reason): InventoryDocument
    {
        return $this->reverseDocument($actor, $document, $reason);
    }

    private function reverseDocument(User $actor, InventoryDocument $document, string $reason, bool $grouped = false): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document, $reason, $grouped): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('reverse', $record);

            if ($record->receipt_acceptance_id !== null && ! $grouped) {
                DocumentValues::fail('document', '請從驗收單執行整張沖銷。');
            }

            if ($record->status === 'reversed') {
                $reversal = $record->reversal()->lockForUpdate()->firstOrFail();

                return $reversal->setRelation('lines', $reversal->lines()->lockForUpdate()->get());
            }

            if ($record->status !== 'posted' || $record->type === 'reversal') {
                DocumentValues::fail('document', '只有已過帳的原始單據可以沖銷。');
            }

            $reason = DocumentValues::reason($reason);
            $lines = $record->lines()->lockForUpdate()->get();
            $orderLines = $order === null ? collect() : $this->lockOrderLines($order);
            $balances = $this->lockBalances($lines, $record->warehouse_id);
            $movements = InventoryMovement::query()
                ->whereIn('inventory_document_line_id', $lines->modelKeys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('inventory_document_line_id');

            if ($movements->count() !== $lines->count()
                || $movements->contains(fn (InventoryMovement $movement): bool => $movement->warehouse_id !== $record->warehouse_id)) {
                DocumentValues::fail('document', '原單庫存異動不完整，無法沖銷。');
            }

            $deltas = [];
            $fulfilled = [];
            foreach ($lines as $line) {
                $deltas[$line->id] = bcsub('0', $movements[$line->id]->quantity, 3);

                if ($line->order_line_id !== null) {
                    $fulfilled[$line->order_line_id] = bcsub($fulfilled[$line->order_line_id] ?? '0', $line->quantity, 3);
                }
            }

            foreach ($this->calculateBalances($lines, $balances, $deltas) as $productId => $quantity) {
                $balances[$productId]->update(['quantity' => $quantity]);
            }

            $postedAt = now();
            $reversal = InventoryDocument::query()->create([
                'number' => DocumentValues::number('reversal'),
                'type' => 'reversal',
                'status' => 'posted',
                'document_date' => $postedAt->toDateString(),
                'order_id' => $record->order_id,
                'warehouse_id' => $record->warehouse_id,
                'reason' => $reason,
                'created_by' => $actor->id,
                'posted_at' => $postedAt,
                'posted_by' => $actor->id,
                'reversal_of_id' => $record->id,
            ]);

            foreach ($lines as $line) {
                $reversalLine = $reversal->lines()->create([
                    'order_line_id' => $line->order_line_id,
                    'product_id' => $line->product_id,
                    'product_sku' => $line->product_sku,
                    'product_name' => $line->product_name,
                    'unit' => $line->unit,
                    'quantity' => $deltas[$line->id],
                    'unit_price' => $line->unit_price,
                    'amount' => $line->amount === null ? null : bcsub('0', $line->amount, 0),
                ]);
                $reversalLine->movement()->create([
                    'product_id' => $line->product_id,
                    'warehouse_id' => $record->warehouse_id,
                    'quantity' => $deltas[$line->id],
                    'posted_at' => $postedAt,
                    'user_id' => $actor->id,
                    'reversal_of_id' => $movements[$line->id]->id,
                ]);
            }

            if ($order !== null) {
                $this->recordFulfillment($order, $orderLines, $fulfilled);
            }

            $record->update([
                'status' => 'reversed',
                'reversed_at' => $postedAt,
                'reversed_by' => $actor->id,
            ]);
            AuditLog::record($actor, 'inventory.reversed', $record, [
                'number' => $record->number,
                'reversal_number' => $reversal->number,
                'reversal_id' => $reversal->id,
                'reason' => $reason,
            ]);

            return $reversal->load('lines');
        }, 5);
    }

    /**
     * @return array{InventoryDocument, ?Order}
     */
    private function lockDocumentAndOrder(InventoryDocument $document): array
    {
        // The source cannot change after draft creation. Lock it before the document for every writer.
        $sourceId = InventoryDocument::query()->select('order_id')->findOrFail($document->getKey())->order_id;
        $order = $sourceId === null ? null : $this->lockOrder($sourceId);
        $record = InventoryDocument::query()->lockForUpdate()->findOrFail($document->getKey());

        return [$record, $order];
    }

    private function lockOrder(int $orderId): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($orderId);
    }

    private function lockOrderLines(Order $order): Collection
    {
        return $order->lines()->lockForUpdate()->get()->keyBy('id');
    }

    private function assertSourceAvailable(?Order $order, string $type): void
    {
        $expected = $type === 'receipt' ? 'purchase' : 'sales';

        if ($order?->type === $expected && $order->status === 'closed') {
            DocumentValues::fail('order', '來源訂單已結清，無法過帳。請至庫存單據詳情作廢草稿。');
        }

        if ($order === null || $order->type !== $expected || $order->status !== 'confirmed') {
            DocumentValues::fail('order', '請選擇已確認且尚有未交量的相符來源訂單。');
        }
    }

    private function draftFulfillmentLines(Order $order, array $input): array
    {
        $orderLines = $this->lockOrderLines($order);
        $lines = [];

        foreach ($input as $index => $line) {
            $source = $orderLines->get($line['order_line_id']);

            if ($source === null) {
                DocumentValues::fail("lines.{$index}.order_line_id", '明細須來自所選的訂單。');
            }

            $quantity = DocumentValues::quantity($line['quantity'], "lines.{$index}.quantity");
            $lines[] = new InventoryDocumentLine([
                'order_line_id' => $source->id,
                'product_id' => $source->product_id,
                'product_sku' => $source->product_sku,
                'product_name' => $source->product_name,
                'unit' => $source->unit,
                'quantity' => $quantity,
                'unit_price' => $source->unit_price,
                'amount' => DocumentValues::amount($quantity, $source->unit_price),
            ]);
        }

        $pending = $order->type === 'purchase' ? $order->confirmedReceiptQuantities(lock: true)->all() : [];
        $this->verifyFulfillment(collect($lines), $orderLines, $pending);

        return array_map(fn (InventoryDocumentLine $line): array => $line->getAttributes(), $lines);
    }

    private function draftStockLines(string $type, array $input): array
    {
        $products = Product::query()
            ->whereIn('id', array_column($input, 'product_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $lines = [];
        $seen = [];

        foreach ($input as $index => $line) {
            $product = $products->get($line['product_id']);

            if ($product === null || ($type === 'opening' && ! $product->is_active)) {
                DocumentValues::fail("lines.{$index}.product_id", '請選擇符合單據要求的商品。');
            }

            if ($type === 'opening' && isset($seen[$product->id])) {
                DocumentValues::fail("lines.{$index}.product_id", "品號 {$product->sku} 只能在期初單據出現一次。");
            }

            $seen[$product->id] = true;
            $lines[] = [
                'product_id' => $product->id,
                'product_sku' => $product->sku,
                'product_name' => $product->name,
                'unit' => $product->unit,
                'quantity' => DocumentValues::quantity($line['quantity'], "lines.{$index}.quantity", $type === 'adjustment'),
            ];
        }

        return $lines;
    }

    private function verifyFulfillment(Collection $lines, Collection $orderLines, array $quantities = []): array
    {
        foreach ($lines as $index => $line) {
            $source = $orderLines->get($line->order_line_id);

            if ($source === null || $source->product_id !== $line->product_id) {
                DocumentValues::fail("lines.{$index}.order_line_id", "品號 {$line->product_sku} 與來源訂單明細不符。");
            }

            $quantity = bcadd($quantities[$source->id] ?? '0', $line->quantity, 3);

            if (bccomp($quantity, $source->remaining_quantity, 3) > 0) {
                DocumentValues::fail("lines.{$index}.quantity", "品號 {$line->product_sku} 累計 {$quantity}，超過來源明細的未交量 {$source->remaining_quantity}。");
            }

            $quantities[$source->id] = $quantity;
        }

        return $quantities;
    }

    private function assertPostableLine(InventoryDocumentLine $line, string $type, array $fulfilled): void
    {
        $signed = bccomp($line->quantity, '0', 3);
        $invalidQuantity = $type === 'adjustment' ? $signed === 0 : $signed !== 1;
        $sourceMatches = in_array($type, ['receipt', 'shipment'], true)
            ? isset($fulfilled[$line->order_line_id])
            : $line->order_line_id === null;

        if ($invalidQuantity || ! $sourceMatches) {
            DocumentValues::fail('document', "品號 {$line->product_sku} 的數量或來源不符。");
        }
    }

    private function lockBalances(Collection $lines, int $warehouseId): Collection
    {
        $productIds = $lines->pluck('product_id')->unique()->sort()->values();
        $query = StockBalance::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->orderBy('product_id')
            ->lockForUpdate();
        $balances = $query->get()->keyBy('product_id');
        $missing = $productIds->diff($balances->keys());

        if ($missing->isNotEmpty()) {
            StockBalance::query()->insertOrIgnore($missing->map(fn (int $productId): array => [
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'quantity' => '0.000',
            ])->values()->all());
            $balances = $query->get()->keyBy('product_id');
        }

        return $balances;
    }

    private function assertOpeningAllowed(Collection $lines, int $warehouseId): void
    {
        $seen = [];

        foreach ($lines as $index => $line) {
            $existing = DB::table('inventory_movements as original_movement')
                ->leftJoin('inventory_movements as reversal_movement', 'reversal_movement.reversal_of_id', '=', 'original_movement.id')
                ->where('original_movement.product_id', $line->product_id)
                ->where('original_movement.warehouse_id', $warehouseId)
                ->whereNull('original_movement.reversal_of_id')
                ->whereNull('reversal_movement.id')
                ->select('original_movement.id')
                ->lockForUpdate()
                ->first();

            if ($existing !== null || isset($seen[$line->product_id])) {
                DocumentValues::fail("lines.{$index}.quantity", "品號 {$line->product_sku} 已有有效庫存異動，無法再過帳期初。");
            }

            $seen[$line->product_id] = true;
        }
    }

    private function calculateBalances(Collection $lines, Collection $balances, array $deltas): array
    {
        $groups = $lines->groupBy('product_id');
        $quantities = [];

        foreach ($groups as $productId => $entries) {
            $first = $entries->first();
            $balance = $balances->get($productId);

            if ($balance === null) {
                DocumentValues::fail('document', "品號 {$first->product_sku} 缺少庫存餘額。");
            }

            $after = $entries->reduce(
                fn (string $quantity, InventoryDocumentLine $line): string => bcadd($quantity, $deltas[$line->id], 3),
                $balance->quantity,
            );

            if (bccomp($after, '0', 3) < 0) {
                DocumentValues::fail('document', "品號 {$first->product_sku} 庫存不足，目前可用庫存 {$balance->quantity}。");
            }

            if (bccomp($after, DocumentValues::MAX_QUANTITY, 3) > 0) {
                DocumentValues::fail('document', "品號 {$first->product_sku} 超過可保存的庫存數量。");
            }

            $quantities[$productId] = $after;
        }

        return $quantities;
    }

    private function recordFulfillment(Order $order, Collection $orderLines, array $changes): void
    {
        foreach ($changes as $orderLineId => $quantity) {
            $line = $orderLines->get($orderLineId);
            $processed = bcadd($line->processed_quantity, $quantity, 3);
            $line->update(['processed_quantity' => $processed]);
        }

        if ($order->status !== 'closed') {
            $hasRemaining = $orderLines->contains(fn (OrderLine $line): bool => bccomp($line->remaining_quantity, '0', 3) > 0);
            $order->update(['status' => $hasRemaining ? 'confirmed' : 'fulfilled']);
        }
    }
}
