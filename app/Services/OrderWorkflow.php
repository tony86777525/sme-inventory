<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final class OrderWorkflow
{
    /**
     * @param  array<array{product_id: int, quantity: string, unit_price?: string}>  $lines
     */
    public function saveDraft(
        User $actor,
        string $type,
        int $partyId,
        string $date,
        array $lines,
        ?Order $order = null,
        ?Order $supplementOf = null,
        ?string $supplementKind = null,
    ): Order {
        $input = Validator::make(
            ['type' => $type, 'date' => $date, 'lines' => array_values($lines)],
            [
                'type' => ['required', 'in:purchase,sales'],
                'date' => ['required', 'date_format:Y-m-d'],
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.product_id' => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required'],
                'lines.*.unit_price' => ['nullable'],
            ],
        )->validate();

        return DB::transaction(function () use ($actor, $type, $partyId, $date, $input, $order, $supplementOf, $supplementKind): Order {
            $record = $order === null ? new Order : $this->lockOrder($order);
            $source = null;

            if ($record->exists) {
                Gate::forUser($actor)->authorize('update', $record);

                if ($record->status !== 'draft' || $record->type !== $type) {
                    DocumentValues::fail('order', '只有草稿可以修改，單據類型無法變更。');
                }
            } else {
                Gate::forUser($actor)->authorize('create', [Order::class, $type]);
            }

            if ($supplementOf !== null) {
                $source = $this->lockOrder($supplementOf);
                Gate::forUser($actor)->authorize('supplement', $source);

                if ($record->exists || $type !== 'purchase' || ! in_array($source->status, ['confirmed', 'fulfilled', 'closed'], true)) {
                    DocumentValues::fail('order', '請從已確認的採購單建立補單。');
                }

                if (! in_array($supplementKind, [Order::PAID_SUPPLEMENT, Order::GIFT_SUPPLEMENT], true)) {
                    DocumentValues::fail('kind', '請選擇補單類型。');
                }

                $record->fill([
                    'supplement_of_id' => $source->id,
                    'supplement_kind' => $supplementKind,
                    'supplier_id' => $source->supplier_id,
                ]);
            }

            if ($record->supplement_of_id !== null) {
                $partyId = $record->supplier_id;
            }

            $party = $this->activeParty($type, $partyId);
            $products = $this->products(array_column($input['lines'], 'product_id'));
            $lines = [];

            foreach ($input['lines'] as $index => $line) {
                $product = $products->get($line['product_id']);

                if (! $product?->is_active) {
                    DocumentValues::fail("lines.{$index}.product_id", '請選擇啟用中的商品。');
                }

                $quantity = DocumentValues::quantity($line['quantity'], "lines.{$index}.quantity");
                $unitPrice = $record->supplement_kind === Order::GIFT_SUPPLEMENT
                    ? '0.0000'
                    : DocumentValues::price($line['unit_price'] ?? null, "lines.{$index}.unit_price");

                if ($record->supplement_kind === Order::PAID_SUPPLEMENT && bccomp($unitPrice, '0', 4) <= 0) {
                    DocumentValues::fail("lines.{$index}.unit_price", '一般補單的單價須大於零。贈品請開立零元贈品補單。');
                }

                $lines[] = [
                    'product_id' => $product->id,
                    'product_sku' => $product->sku,
                    'product_name' => $product->name,
                    'unit' => $product->unit,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'amount' => DocumentValues::amount($quantity, $unitPrice),
                ];
            }

            $record->fill([
                'order_date' => $date,
                'customer_id' => $type === 'sales' ? $party->id : null,
                'supplier_id' => $type === 'purchase' ? $party->id : null,
                'party_name' => $party->name,
            ]);

            if (! $record->exists) {
                $record->fill([
                    'number' => DocumentValues::number($type),
                    'type' => $type,
                    'status' => 'draft',
                    'created_by' => $actor->id,
                ]);
            }

            $record->save();
            $record->lines()->delete();
            $record->lines()->createMany($lines);

            if ($source !== null) {
                AuditLog::record($actor, 'order.supplement_created', $record, [
                    'number' => $record->number,
                    'source_order' => $source->number,
                    'kind' => $record->supplement_kind,
                ]);
            }

            return $record->load('lines');
        }, 5);
    }

    /** @param array<int, string> $quantities */
    public function reducePurchaseQuantities(User $actor, Order $order, array $quantities, string $reason): Order
    {
        return DB::transaction(function () use ($actor, $order, $quantities, $reason): Order {
            $record = $this->lockOrder($order);
            Gate::forUser($actor)->authorize('reducePurchaseQuantities', $record);

            if ($record->status !== 'confirmed') {
                DocumentValues::fail('order', '只有待履約的採購單可以調減訂購量。');
            }

            $reason = DocumentValues::reason($reason);
            $lines = $record->lines()->lockForUpdate()->get()->keyBy('id');
            $confirmed = $record->confirmedReceiptQuantities(lock: true);
            $changes = [];

            foreach ($quantities as $lineId => $input) {
                $line = $lines->get($lineId);
                if ($line === null) {
                    DocumentValues::fail('order', '要調減的品項必須是此採購單的明細。');
                }

                $field = "quantities.{$lineId}";
                $quantity = DocumentValues::quantity($input, $field, allowZero: true);
                $received = bcadd($line->processed_quantity, $confirmed->get($lineId, '0.000'), 3);
                if (bccomp($quantity, $line->quantity, 3) > 0 || bccomp($quantity, $received, 3) < 0) {
                    DocumentValues::fail($field, "調減後數量須介於已入庫及待驗合計 {$received} 與目前訂購量 {$line->quantity} 之間。");
                }

                if ($quantity === $line->quantity) {
                    continue;
                }

                $amount = DocumentValues::amount($quantity, $line->unit_price);
                $changes[] = [
                    'order_line_id' => $line->id,
                    'product_sku' => $line->product_sku,
                    'quantity_before' => $line->quantity,
                    'quantity_after' => $quantity,
                    'amount_before' => $line->amount,
                    'amount_after' => $amount,
                ];
                $line->update(['quantity' => $quantity, 'amount' => $amount]);
            }

            if ($changes === []) {
                DocumentValues::fail('order', '請至少調減一項訂購量。');
            }

            if (! $lines->contains(fn (OrderLine $line): bool => bccomp($line->quantity, '0', 3) > 0)) {
                DocumentValues::fail('order', '整張採購單未收料且不再採購時，請作廢或結清訂單。');
            }

            if (! $lines->contains(fn (OrderLine $line): bool => bccomp($line->remaining_quantity, '0', 3) > 0)) {
                $record->update(['status' => 'fulfilled']);
            }

            AuditLog::record($actor, 'order.quantities_reduced', $record, [
                'number' => $record->number,
                'reason' => $reason,
                'lines' => $changes,
            ]);

            return $record->setRelation('lines', $lines->values());
        }, 5);
    }

    public function confirm(User $actor, Order $order): Order
    {
        return DB::transaction(function () use ($actor, $order): Order {
            $record = $this->lockOrder($order);
            Gate::forUser($actor)->authorize('confirm', $record);

            if ($record->status !== 'draft') {
                DocumentValues::fail('order', '只有草稿可以確認。');
            }

            $this->activeParty($record->type, $record->supplier_id ?? $record->customer_id);
            $lines = $record->lines()->lockForUpdate()->get();
            $products = $this->products($lines->pluck('product_id')->all());

            if ($lines->isEmpty()) {
                DocumentValues::fail('lines', '訂單至少須保留一筆品項。');
            }

            foreach ($lines as $line) {
                if (! $products->get($line->product_id)?->is_active) {
                    DocumentValues::fail('lines', "品號 {$line->product_sku} 已停用，請更新訂單品項。");
                }
            }

            $record->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
                'confirmed_by' => $actor->id,
            ]);
            AuditLog::record($actor, 'order.confirmed', $record, ['number' => $record->number]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    public function close(User $actor, Order $order, string $reason): Order
    {
        return DB::transaction(function () use ($actor, $order, $reason): Order {
            $record = $this->lockOrder($order);
            Gate::forUser($actor)->authorize('close', $record);

            if ($record->status !== 'confirmed') {
                DocumentValues::fail('order', '只有尚有未交量的已確認訂單可以結清。');
            }

            $this->assertNoPendingReceipts($record);
            $reason = DocumentValues::reason($reason);
            $lines = $record->lines()->lockForUpdate()->get();
            $closed = [];

            foreach ($lines as $line) {
                $quantity = $line->remaining_quantity;
                $line->update(['closed_quantity' => $quantity]);
                $closed[$line->id] = $quantity;
            }

            $record->update([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'close_reason' => $reason,
            ]);
            AuditLog::record($actor, 'order.closed', $record, [
                'number' => $record->number,
                'reason' => $reason,
                'closed_quantities' => $closed,
            ]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    public function void(User $actor, Order $order, string $reason): Order
    {
        return DB::transaction(function () use ($actor, $order, $reason): Order {
            $record = $this->lockOrder($order);
            Gate::forUser($actor)->authorize('void', $record);

            $lines = $record->lines()->lockForUpdate()->get();
            $processed = $lines->contains(fn (OrderLine $line): bool => bccomp($line->processed_quantity, '0', 3) > 0);

            if (! in_array($record->status, ['draft', 'confirmed'], true) || $processed) {
                DocumentValues::fail('order', '只有草稿或尚無有效收出貨的訂單可以作廢。');
            }

            $this->assertNoPendingReceipts($record);
            $reason = DocumentValues::reason($reason);
            $record->update([
                'status' => 'void',
                'voided_at' => now(),
                'voided_by' => $actor->id,
                'void_reason' => $reason,
            ]);
            AuditLog::record($actor, 'order.voided', $record, ['number' => $record->number, 'reason' => $reason]);

            return $record->setRelation('lines', $lines);
        }, 5);
    }

    private function lockOrder(Order $order): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    private function assertNoPendingReceipts(Order $order): void
    {
        if ($order->type === 'purchase' && $order->inventoryDocuments()
            ->where('type', 'receipt')
            ->where('status', InventoryDocument::PENDING_POST)
            ->orderBy('id')
            ->lockForUpdate()
            ->first(['id']) !== null) {
            DocumentValues::fail('order', '此採購單尚有待驗收的收料單。請先驗收入庫，或確認無須入庫後由倉管作廢收料單。');
        }
    }

    private function activeParty(string $type, int $partyId): Customer|Supplier
    {
        $party = $type === 'purchase' ? Supplier::query() : Customer::query();
        $party = $party->lockForUpdate()->find($partyId);

        if (! $party?->is_active) {
            DocumentValues::fail('party_id', $type === 'purchase' ? '請選擇啟用中的供應商。' : '請選擇啟用中的客戶。');
        }

        return $party;
    }

    private function products(array $productIds): Collection
    {
        return Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}
