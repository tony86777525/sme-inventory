<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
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
     * @param  array<array{product_id: int, quantity: string, unit_price: string}>  $lines
     */
    public function saveDraft(User $actor, string $type, int $partyId, string $date, array $lines, ?Order $order = null): Order
    {
        $input = Validator::make(
            ['type' => $type, 'date' => $date, 'lines' => array_values($lines)],
            [
                'type' => ['required', 'in:purchase,sales'],
                'date' => ['required', 'date_format:Y-m-d'],
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.product_id' => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required'],
                'lines.*.unit_price' => ['required'],
            ],
        )->validate();

        return DB::transaction(function () use ($actor, $type, $partyId, $date, $input, $order): Order {
            $record = $order === null ? new Order : $this->lockOrder($order);

            if ($record->exists) {
                Gate::forUser($actor)->authorize('update', $record);

                if ($record->status !== 'draft' || $record->type !== $type) {
                    DocumentValues::fail('order', '只有草稿可以修改，單據類型無法變更。');
                }
            } else {
                Gate::forUser($actor)->authorize('create', [Order::class, $type]);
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
                $unitPrice = DocumentValues::price($line['unit_price'], "lines.{$index}.unit_price");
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

            return $record->load('lines');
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
