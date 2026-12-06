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
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final class InventoryWorkflow
{
    /**
     * @param  array<array{order_line_id?: int, product_id?: int, quantity: string, suggested_handling?: string}>  $lines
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
        $fulfillment = $type === 'receipt';
        $idField = $fulfillment ? 'order_line_id' : 'product_id';
        $input = Validator::make(
            ['type' => $type, 'date' => $date, 'lines' => array_values($lines)],
            [
                'type' => ['required', 'in:receipt,opening,adjustment'],
                'date' => ['required', 'date_format:Y-m-d'],
                'lines' => ['required', 'array', 'min:1'],
                "lines.*.{$idField}" => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required'],
                'lines.*.suggested_handling' => ['sometimes', 'required', 'in:normal,gift'],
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

            if ($type === 'receipt') {
                $warehouseId = null;
                $reason = null;
            } else {
                $warehouseId ??= $record->warehouse_id ?? Warehouse::defaultId();
                $this->assertActiveWarehouse($warehouseId);
            }

            $record->fill([
                'document_date' => $date,
                'reason' => $reason,
                'warehouse_id' => $warehouseId,
            ]);

            if (! $record->exists) {
                $record->fill([
                    'status' => 'draft',
                    'type' => $type,
                    'order_id' => $source?->id,
                    'created_by' => $actor->id,
                ]);
                DocumentValues::saveNewDocument($record, $type);
            } else {
                $record->save();
            }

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

            if (! $record->canBeVoided(lock: true)) {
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

            if (in_array($record->status, [InventoryDocument::PENDING_POST, 'posted'], true)) {
                return $record;
            }

            $lines = $record->lines()->lockForUpdate()->get();
            if ($record->status !== 'draft' || $lines->isEmpty()) {
                DocumentValues::fail('document', '只有具備品項的收料草稿可以確認。');
            }

            $this->assertSourceAvailable($order, 'receipt');
            $orderLines = $this->lockOrderLines($order);
            $this->validateReceiptLines($order, $lines, $orderLines);
            foreach ($lines as $line) {
                $suggestion = $line->suggested_handling ?? 'normal';
                $line->update([
                    'suggested_handling' => $suggestion,
                    'receipt_kind' => $suggestion === 'normal' ? 'normal' : 'gift',
                    'processing_status' => 'pending',
                ]);
            }

            $record->update(['status' => InventoryDocument::PENDING_POST]);
            AuditLog::record($actor, 'inventory.receipt_confirmed', $record, ['number' => $record->number]);
            $notification = Notification::make()->title('收料完成，請驗收')
                ->body("採購單 {$order->number} 的收料單 {$record->number} 已送達。")->toDatabase();
            $buyers = User::where('is_active', true)->whereRelation('roles', 'key', 'purchasing')->get();
            foreach ($buyers as $buyer) {
                $buyer->notifyNow($notification);
            }

            return $record->load('lines');
        }, 5);
    }

    public function post(User $actor, InventoryDocument $document): InventoryDocument
    {
        return $this->postDocument($actor, $document);
    }

    public function previewPurchaseAcceptance(User $actor, Order $order): array
    {
        Gate::forUser($actor)->authorize('create', ReceiptAcceptance::class);

        $this->assertAcceptanceOrder($order);
        $eligible = InventoryDocumentLine::query()->eligibleForAcceptance($order)->with('document')->orderBy('id')->get();

        return ['receipts' => $eligible->groupBy('inventory_document_id')->map(fn ($rows) => [
            'id' => $rows->first()->inventory_document_id,
            'number' => $rows->first()->document->number,
            'lines' => $rows->map(fn ($line) => [
                'id' => $line->id,
                'order_line_id' => $line->supplement_order_line_id ?? $line->order_line_id,
                'product' => $line->product_sku.' '.$line->product_name,
                'unit' => $line->unit,
                'quantity' => $line->quantity,
                'handling' => $line->supplement_order_line_id ? 'supplement' : $line->receipt_kind,
                'suggested_handling' => $line->supplement_order_line_id ? 'supplement' : ($line->suggested_handling ?? $line->receipt_kind),
            ])->values()->all(),
        ])->values()->all()];
    }

    public function acceptPurchase(User $actor, Order $order, array $lines): ReceiptAcceptance
    {
        Gate::forUser($actor)->authorize('create', ReceiptAcceptance::class);
        $rows = Validator::make(['lines' => array_values($lines)], [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*' => ['required', 'array:receipt_line_id,handling,warehouse_id'],
            'lines.*.receipt_line_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.handling' => ['required', 'in:normal,gift,increase,defer,return,supplement'],
            'lines.*.warehouse_id' => ['nullable', 'integer', 'min:1'],
        ])->validate()['lines'];

        return DB::transaction(function () use ($actor, $order, $rows) {
            $record = $this->lockAcceptanceOrder($order->id);
            $this->assertAcceptanceOrder($record);
            $orderLines = $this->lockOrderLines($record);
            $sources = InventoryDocumentLine::query()->eligibleForAcceptance($record)
                ->whereKey(array_column($rows, 'receipt_line_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($sources->count() !== count($rows)) {
                DocumentValues::fail('lines', '明細已處理或不屬於此採購單，請重新選取。');
            }
            $eligibleIds = InventoryDocumentLine::query()->eligibleForAcceptance($record)
                ->whereIn('inventory_document_id', $sources->pluck('inventory_document_id')->unique())
                ->orderBy('id')->lockForUpdate()->get(['id'])->modelKeys();
            if (count($eligibleIds) !== count($rows)) {
                DocumentValues::fail('lines', '選入的收料單須一次處理全部可驗收明細。');
            }
            $now = now();
            $acceptance = new ReceiptAcceptance([
                'order_id' => $record->id,
                'created_by' => $actor->id, 'accepted_by' => $actor->id, 'accepted_at' => $now,
            ]);
            DocumentValues::saveNewDocument($acceptance, 'acceptance');
            $fulfilled = [];
            $deferred = [];
            foreach ($rows as $row) {
                $line = $sources[$row['receipt_line_id']];
                $orderLine = $orderLines[$line->supplement_order_line_id ?? $line->order_line_id];
                $handling = $row['handling'];
                $allowed = $line->supplement_order_line_id !== null ? ['supplement']
                    : ($line->receipt_kind === 'normal' ? ['normal'] : ['gift', 'increase', 'defer', 'return']);
                if (! in_array($handling, $allowed, true)) {
                    DocumentValues::fail('lines', '收料明細的處理方式與來源不符。');
                }
                if ($handling === 'defer') {
                    $this->assertActiveWarehouse($row['warehouse_id'] ?? null);
                    $deferred[] = $row;

                    continue;
                }

                $warehouseId = $handling === 'return' ? null : ($row['warehouse_id'] ?? null);
                if ($handling !== 'return') {
                    $this->assertActiveWarehouse($warehouseId);
                }
                $price = in_array($handling, ['gift', 'return'], true) ? '0.0000' : $orderLine->unit_price;
                if ($handling === 'increase') {
                    $this->adjustOrderedQuantity($actor, $acceptance, $orderLine, $line->quantity);
                }
                if (! in_array($handling, ['gift', 'return'], true)) {
                    $fulfilled[$orderLine->id] = bcadd($fulfilled[$orderLine->id] ?? '0', $line->quantity, 3);
                    if (bccomp($fulfilled[$orderLine->id], $orderLine->remaining_quantity, 3) > 0) {
                        DocumentValues::fail('lines', '驗收數量超過採購明細的剩餘履約量。');
                    }
                }
                $entry = $acceptance->lines()->create([
                    'receipt_line_id' => $line->id, 'order_line_id' => $orderLine->id,
                    'product_id' => $line->product_id, 'warehouse_id' => $warehouseId,
                    'quantity' => $line->quantity, 'unit_price' => $price,
                    'amount' => DocumentValues::amount($line->quantity, $price), 'handling' => $handling,
                ]);
                if ($entry->postsInventory()) {
                    InventoryMovement::create([
                        'inventory_document_line_id' => $line->id, 'receipt_acceptance_line_id' => $entry->id,
                        'product_id' => $line->product_id, 'warehouse_id' => $warehouseId,
                        'quantity' => $line->quantity, 'user_id' => $actor->id, 'posted_at' => $now,
                    ]);
                }
                $line->update(['processing_status' => 'processed']);
            }
            if ($deferred !== []) {
                $supplement = app(OrderWorkflow::class)->createSupplement(
                    $actor, $record, $now->toDateString(), array_column($deferred, 'receipt_line_id'),
                );
                $supplementAcceptance = $this->acceptPurchase($actor, $supplement, array_map(fn (array $row): array => [
                    'receipt_line_id' => $row['receipt_line_id'], 'handling' => 'supplement', 'warehouse_id' => $row['warehouse_id'],
                ], $deferred));
                foreach ($deferred as $row) {
                    $line = $sources[$row['receipt_line_id']];
                    $acceptance->lines()->create([
                        'receipt_line_id' => $line->id, 'order_line_id' => $line->order_line_id,
                        'product_id' => $line->product_id, 'warehouse_id' => null,
                        'quantity' => $line->quantity, 'unit_price' => '0.0000', 'amount' => '0', 'handling' => 'defer',
                        'supplement_order_id' => $supplement->id, 'supplement_acceptance_id' => $supplementAcceptance->id,
                    ]);
                }
            }
            $this->applyAcceptanceBalances($acceptance->lines, reversing: false);
            $this->recordFulfillment($record, $orderLines, $fulfilled);
            $this->refreshReceiptStatuses($sources->pluck('inventory_document_id')->unique(), $actor);
            AuditLog::record($actor, 'inventory.acceptance_completed', $acceptance, [
                'number' => $acceptance->number, 'order_number' => $record->number, 'receipt_line_ids' => $sources->keys()->all(),
            ]);

            return $acceptance;
        }, 5);
    }

    public function reverseAcceptance(User $actor, ReceiptAcceptance $acceptance, string $reason): ReceiptAcceptance
    {
        Gate::forUser($actor)->authorize('reverse', $acceptance);

        return DB::transaction(function () use ($actor, $acceptance, $reason) {
            $order = $this->lockAcceptanceOrder($acceptance->order_id);
            $record = ReceiptAcceptance::query()->lockForUpdate()->findOrFail($acceptance->id);
            if ($record->reversed_at !== null) {
                return $record;
            }
            $reason = DocumentValues::reason($reason);
            $entries = $record->lines()->lockForUpdate()->get();
            if ($entries->isEmpty()) {
                DocumentValues::fail('document', '驗收單無過帳明細。');
            }
            $orderLines = $this->lockOrderLines($order);
            $sources = InventoryDocumentLine::whereKey($entries->pluck('receipt_line_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->applyAcceptanceBalances($entries, reversing: true);
            $fulfilled = [];
            foreach ($entries as $entry) {
                if ($entry->handling === 'defer') {
                    continue;
                }
                $source = $sources[$entry->receipt_line_id];
                $source->update(['processing_status' => 'pending']);
                if ($entry->handling === 'return') {
                    continue;
                }
                $movement = InventoryMovement::where('receipt_acceptance_line_id', $entry->id)
                    ->whereNull('reversal_of_id')->lockForUpdate()->sole();
                $delta = bcsub('0', $entry->quantity, 3);
                InventoryMovement::create([
                    'inventory_document_line_id' => $source->id, 'receipt_acceptance_line_id' => $entry->id,
                    'product_id' => $entry->product_id, 'warehouse_id' => $entry->warehouse_id,
                    'quantity' => $delta, 'user_id' => $actor->id, 'posted_at' => now(), 'reversal_of_id' => $movement->id,
                ]);
                $id = $entry->order_line_id;
                if ($entry->handling !== 'gift') {
                    $fulfilled[$id] = bcadd($fulfilled[$id] ?? '0', $delta, 3);
                }
                if ($entry->handling === 'increase') {
                    $this->adjustOrderedQuantity($actor, $record, $orderLines[$id], $delta);
                }
            }
            $this->refreshReceiptStatuses($entries->where('handling', '!=', 'defer')
                ->map(fn ($entry) => $sources[$entry->receipt_line_id]->inventory_document_id)->unique(), $actor);
            $this->recordFulfillment($order, $orderLines, $fulfilled);
            $record->update(['reversed_at' => now()]);
            AuditLog::record($actor, 'inventory.acceptance_reversed', $record, [
                'number' => $record->number, 'reason' => $reason,
            ]);

            return $record;
        }, 5);
    }

    private function lockAcceptanceOrder(int $id): Order
    {
        // The original order serializes all writers that can touch the same physical receipt.
        $sourceId = Order::whereKey($id)->value('supplement_of_id');
        if ($sourceId !== null) {
            $this->lockOrder($sourceId);
        }

        return $this->lockOrder($id);
    }

    private function assertAcceptanceOrder(Order $order): void
    {
        if ($order->type !== 'purchase' || ! in_array($order->status, ['confirmed', 'fulfilled'], true)) {
            DocumentValues::fail('order', '請選擇待履約或已履約的採購單。');
        }
    }

    private function applyAcceptanceBalances(Collection $entries, bool $reversing): void
    {
        foreach ($entries->filter(fn ($entry): bool => $entry->postsInventory())->groupBy('warehouse_id')->sortKeys() as $warehouseId => $group) {
            $deltas = $group->mapWithKeys(fn ($entry) => [
                $entry->id => $reversing ? bcsub('0', $entry->quantity, 3) : $entry->quantity,
            ])->all();
            $this->updateBalances($group, $warehouseId, $deltas);
        }
    }

    private function refreshReceiptStatuses(Collection $receiptIds, User $actor): void
    {
        foreach ($receiptIds as $receiptId) {
            $receipt = InventoryDocument::query()->lockForUpdate()->findOrFail($receiptId);
            $pending = $receipt->lines()->where('processing_status', 'pending')->lockForUpdate()->first(['id']) !== null;
            $receipt->update([
                'status' => $pending ? InventoryDocument::PENDING_POST : 'posted',
                'posted_at' => $pending ? null : ($receipt->posted_at ?? now()),
                'posted_by' => $pending ? null : ($receipt->posted_by ?? $actor->id),
            ]);
        }
    }

    private function adjustOrderedQuantity(User $actor, ReceiptAcceptance $acceptance, OrderLine $line, string $delta): void
    {
        $quantity = DocumentValues::quantity(bcadd($line->quantity, $delta, 3), 'quantity');
        $amount = DocumentValues::amount($quantity, $line->unit_price);
        AuditLog::record($actor, str_starts_with($delta, '-') ? 'order.increase_reversed' : 'order.quantities_increased', $acceptance->order, [
            'number' => $acceptance->order->number, 'acceptance_id' => $acceptance->id, 'order_line_id' => $line->id,
            'quantity_before' => $line->quantity, 'quantity_after' => $quantity, 'amount_before' => $line->amount,
            'amount_after' => $amount,
        ]);
        $line->update(['quantity' => $quantity, 'amount' => $amount]);
    }

    private function postDocument(User $actor, InventoryDocument $document): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('post', $record);

            if ($record->type === 'receipt') {
                DocumentValues::fail('document', '請由採購在「採購 → 驗收單」選取收料明細並指定入庫倉別。');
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
            if ($order !== null || ! in_array($record->type, ['opening', 'adjustment'], true)) {
                DocumentValues::fail('document', '單據類型與來源不符。');
            }

            $this->assertActiveWarehouse($record->warehouse_id);
            $deltas = [];
            foreach ($lines as $line) {
                $this->assertPostableLine($line, $record->type, $fulfilled);
                $deltas[$line->id] = $line->quantity;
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

    private function assertActiveWarehouse(?int $warehouseId): void
    {
        if ($warehouseId === null || Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->sharedLock()->first(['id']) === null) {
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

    private function reverseDocument(User $actor, InventoryDocument $document, string $reason): InventoryDocument
    {
        return DB::transaction(function () use ($actor, $document, $reason): InventoryDocument {
            [$record, $order] = $this->lockDocumentAndOrder($document);
            Gate::forUser($actor)->authorize('reverse', $record);

            if ($record->type === 'receipt') {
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
        $expected = 'purchase';

        if ($order?->type === $expected && $order->status === 'closed') {
            DocumentValues::fail('order', '來源訂單已結清，無法過帳。請至庫存單據詳情作廢草稿。');
        }

        if ($type === 'receipt' && $order?->type === 'purchase' && $order->supplement_of_id === null
            && in_array($order->status, ['confirmed', 'fulfilled'], true)) {
            return;
        }

        if ($order === null || $order->type !== $expected || $order->status !== 'confirmed' || $type === 'receipt') {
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
                'suggested_handling' => $order->type === 'purchase' ? ($line['suggested_handling'] ?? 'normal') : null,
                'receipt_kind' => $order->type === 'purchase'
                    ? (($line['suggested_handling'] ?? 'normal') === 'normal' ? 'normal' : 'gift') : null,
                'unit_price' => null,
                'amount' => null,
            ]);
        }

        $this->validateReceiptLines($order, collect($lines), $orderLines);

        return array_map(fn (InventoryDocumentLine $line): array => $line->getAttributes(), $lines);
    }

    private function validateReceiptLines(Order $order, Collection $lines, Collection $orderLines): void
    {
        $reserved = $order->confirmedReceiptQuantities(lock: true);
        $seen = [];

        foreach ($lines->values() as $index => $line) {
            $source = $orderLines->get($line->order_line_id);
            if ($source === null || $source->product_id !== $line->product_id) {
                DocumentValues::fail("lines.{$index}.order_line_id", '明細須來自所選的訂單。');
            }

            $suggestion = $line->suggested_handling ?? 'normal';
            if (! in_array($suggestion, ['normal', 'gift'], true)) {
                DocumentValues::fail("lines.{$index}.suggested_handling", '請選擇有效的收料處理方式。');
            }
            $category = $suggestion === 'normal' ? 'normal' : 'special';
            $key = $source->id.'.'.$category;
            if (isset($seen[$key])) {
                DocumentValues::fail("lines.{$index}.order_line_id", '同一來源品項最多只能有一筆一般及一筆特殊處理明細。');
            }
            $seen[$key] = true;
            $quantity = DocumentValues::quantity($line->quantity, "lines.{$index}.quantity");
            if ($category === 'normal') {
                $remaining = bcsub($source->remaining_quantity, $reserved->get($source->id, '0'), 3);
                $remaining = bccomp($remaining, '0', 3) < 0 ? '0.000' : $remaining;
                if (bccomp($quantity, $remaining, 3) > 0) {
                    DocumentValues::fail("lines.{$index}.quantity", "一般收料數量超過剩餘應交量，目前最多可收 {$remaining} {$source->unit}。");
                }
            }
        }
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
                DocumentValues::fail("lines.{$index}.product_id", '請選擇符合單據要求的子件。');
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

    private function assertPostableLine(InventoryDocumentLine $line, string $type, array $fulfilled): void
    {
        $signed = bccomp($line->quantity, '0', 3);
        $invalidQuantity = $type === 'adjustment' ? $signed === 0 : $signed !== 1;
        $sourceMatches = $type === 'receipt'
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
                $sku = $first->product_sku ?? $first->receiptLine->product_sku;
                DocumentValues::fail('document', "品號 {$sku} 缺少庫存餘額。");
            }

            $after = $entries->reduce(
                fn (string $quantity, $line): string => bcadd($quantity, $deltas[$line->id], 3),
                $balance->quantity,
            );

            if (bccomp($after, '0', 3) < 0) {
                $sku = $first->product_sku ?? $first->receiptLine->product_sku;
                DocumentValues::fail('document', "品號 {$sku} 庫存不足，目前可用庫存 {$balance->quantity}。");
            }

            if (bccomp($after, DocumentValues::MAX_QUANTITY, 3) > 0) {
                $sku = $first->product_sku ?? $first->receiptLine->product_sku;
                DocumentValues::fail('document', "品號 {$sku} 超過可保存的庫存數量。");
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
