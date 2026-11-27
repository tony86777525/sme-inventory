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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

        return DB::transaction(function () use ($actor, $type, $date, $input, $order, $reason, $document, $fulfillment): InventoryDocument {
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

            $record->fill([
                'document_date' => $date,
                'reason' => $reason,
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
                DocumentValues::fail('document', '只有草稿或待過帳收料單可以作廢。');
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
            $this->verifyFulfillment($lines, $this->lockOrderLines($order));

            $record->update(['status' => InventoryDocument::PENDING_POST]);
            AuditLog::record($actor, 'inventory.receipt_confirmed', $record, ['number' => $record->number]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    public function post(User $actor, InventoryDocument $document): InventoryDocument
    {
        return $this->postDocument($actor, $document);
    }

    public function createAcceptance(User $actor, InventoryDocument $receipt): ReceiptAcceptance
    {
        return DB::transaction(function () use ($actor, $receipt): ReceiptAcceptance {
            Gate::forUser($actor)->authorize('create', ReceiptAcceptance::class);
            [$record, $order] = $this->lockDocumentAndOrder($receipt);

            if ($record->type !== 'receipt' || ! $record->readyToPost()) {
                DocumentValues::fail('document', '只有待過帳的收料單可以建立驗收單。');
            }

            $acceptance = $record->acceptance()->lockForUpdate()->first();
            if ($acceptance) {
                return $acceptance;
            }

            $this->assertSourceAvailable($order, 'receipt');

            $acceptance = $record->acceptance()->create([
                'number' => 'AC-'.Str::ulid(),
                'created_by' => $actor->id,
            ]);

            AuditLog::record($actor, 'inventory.acceptance_created', $acceptance, ['number' => $acceptance->number]);

            return $acceptance;
        }, 5);
    }

    public function acceptReceipt(User $actor, ReceiptAcceptance $acceptance, ?string $reviewedComparison = null): InventoryDocument
    {
        Gate::forUser($actor)->authorize('accept', $acceptance);

        return $this->postDocument($actor, $acceptance->receipt, $acceptance->getKey(), $reviewedComparison);
    }

    private function postDocument(User $actor, InventoryDocument $document, ?int $acceptanceId = null, ?string $reviewedComparison = null): InventoryDocument
    {
        $result = DB::transaction(function () use ($actor, $document, $acceptanceId, $reviewedComparison): InventoryDocument|ValidationException {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('post', $record);

            if (in_array($record->status, ['posted', 'reversed'], true)) {
                return $record->setRelation('lines', $record->lines()->lockForUpdate()->get());
            }

            $lines = $record->lines()->lockForUpdate()->get();

            if ($record->type === 'receipt' && ! $record->readyToPost()) {
                DocumentValues::fail('document', '只有待過帳的收料單可以過帳。請由倉管先確認收料單。');
            }

            $acceptance = null;
            if ($record->type === 'receipt') {
                $acceptance = $acceptanceId === null ? null
                    : $record->acceptance()->whereKey($acceptanceId)->lockForUpdate()->first();
                if ($acceptance === null) {
                    DocumentValues::fail('document', '請由業務在「採購 → 驗收單」建立驗收單並確認驗收入庫。');
                }
            }

            if (! $record->readyToPost() || $lines->isEmpty()) {
                DocumentValues::fail('document', '過帳需要至少一筆品項的草稿單據。');
            }

            $orderLines = collect();
            $fulfilled = [];
            $fulfillment = in_array($record->type, ['receipt', 'shipment'], true);

            try {
                if ($fulfillment) {
                    $this->assertSourceAvailable($order, $record->type);
                    $orderLines = $this->lockOrderLines($order);
                    $fulfilled = $this->verifyFulfillment($lines, $orderLines);
                } elseif ($order !== null || ! in_array($record->type, ['opening', 'adjustment'], true)) {
                    DocumentValues::fail('document', '單據類型與來源不符。');
                }

                $balances = $this->lockBalances($lines);
                $deltas = [];
                foreach ($lines as $line) {
                    $this->assertPostableLine($line, $record->type, $fulfilled);
                    $deltas[$line->id] = $record->type === 'shipment' ? bcsub('0', $line->quantity, 3) : $line->quantity;
                }

                if ($record->type === 'opening') {
                    $this->assertOpeningAllowed($lines);
                }

                $newQuantities = $this->calculateBalances($lines, $balances, $deltas);
            } catch (ValidationException $exception) {
                if ($record->type !== 'receipt') {
                    throw $exception;
                }

                $record->update(['status' => 'draft']);
                AuditLog::record($actor, 'inventory.receipt_returned', $record, [
                    'number' => $record->number,
                    'reason' => $exception->getMessage(),
                ]);

                return ValidationException::withMessages($exception->errors() + [
                    'receipt_status' => ['收料單已退回草稿，請由倉管處理。'],
                ]);
            }

            $comparison = $acceptance ? ReceiptAcceptance::compareLines($lines, $orderLines) : null;
            if ($comparison !== null && $reviewedComparison !== null
                && $reviewedComparison !== ReceiptAcceptance::comparisonFingerprint($comparison)) {
                DocumentValues::fail('document', '收料或未交量已更新，請重新比對後確認驗收入庫。');
            }

            foreach ($newQuantities as $productId => $quantity) {
                $balances[$productId]->update(['quantity' => $quantity]);
            }

            $postedAt = now();

            foreach ($lines as $line) {
                $line->movement()->create([
                    'product_id' => $line->product_id,
                    'quantity' => $deltas[$line->id],
                    'posted_at' => $postedAt,
                    'user_id' => $actor->id,
                ]);
            }

            if ($order !== null) {
                $this->recordFulfillment($order, $orderLines, $fulfilled);
            }

            $record->update([
                'status' => 'posted',
                'posted_at' => $postedAt,
                'posted_by' => $actor->id,
            ]);
            if ($acceptance) {
                $acceptance->update([
                    'accepted_at' => $postedAt,
                    'accepted_by' => $actor->id,
                    'comparison' => $comparison,
                ]);
                AuditLog::record($actor, 'inventory.acceptance_completed', $acceptance, ['number' => $acceptance->number]);
            }
            AuditLog::record($actor, 'inventory.posted', $record, [
                'number' => $record->number,
                'type' => $record->type,
            ]);

            return $record->setRelation('lines', $lines);
        }, 5);

        if ($result instanceof ValidationException) {
            throw $result;
        }

        return $result;
    }

    public function reverse(User $actor, InventoryDocument $document, string $reason): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document, $reason): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('reverse', $record);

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
            $balances = $this->lockBalances($lines);
            $movements = InventoryMovement::query()
                ->whereIn('inventory_document_line_id', $lines->modelKeys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('inventory_document_line_id');

            if ($movements->count() !== $lines->count()) {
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

        $this->verifyFulfillment(collect($lines), $orderLines);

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

    private function verifyFulfillment(Collection $lines, Collection $orderLines): array
    {
        $quantities = [];

        foreach ($lines as $index => $line) {
            $source = $orderLines->get($line->order_line_id);

            if ($source === null || $source->product_id !== $line->product_id) {
                DocumentValues::fail("lines.{$index}.order_line_id", "品號 {$line->product_sku} 與來源訂單明細不符。");
            }

            $quantity = bcadd($quantities[$source->id] ?? '0', $line->quantity, 3);

            if (bccomp($quantity, $source->remaining_quantity, 3) > 0) {
                DocumentValues::fail("lines.{$index}.quantity", "品號 {$line->product_sku} 本單合計 {$quantity}，超過來源明細的未交量 {$source->remaining_quantity}。");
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

    private function lockBalances(Collection $lines): Collection
    {
        return StockBalance::query()
            ->whereIn('product_id', $lines->pluck('product_id')->unique()->all())
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('product_id');
    }

    private function assertOpeningAllowed(Collection $lines): void
    {
        $seen = [];

        foreach ($lines as $index => $line) {
            $existing = DB::table('inventory_movements as original_movement')
                ->leftJoin('inventory_movements as reversal_movement', 'reversal_movement.reversal_of_id', '=', 'original_movement.id')
                ->where('original_movement.product_id', $line->product_id)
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
