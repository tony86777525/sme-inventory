<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InventoryDocumentLine;
use App\Models\Order;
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
    ): Order {
        $input = Validator::make(
            ['type' => $type, 'date' => $date, 'lines' => array_values($lines)],
            [
                'type' => ['required', 'in:purchase'],
                'date' => ['required', 'date_format:Y-m-d'],
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.product_id' => ['required', 'integer', 'min:1'],
                'lines.*.quantity' => ['required'],
                'lines.*.unit_price' => ['nullable'],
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
                    DocumentValues::fail("lines.{$index}.product_id", '請選擇啟用中的子件。');
                }

                $quantity = DocumentValues::quantity($line['quantity'], "lines.{$index}.quantity");
                $unitPrice = DocumentValues::price($line['unit_price'] ?? null, "lines.{$index}.unit_price");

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
                'supplier_id' => $party->id,
                'party_name' => $party->name,
            ]);

            if (! $record->exists) {
                $record->fill([
                    'type' => $type,
                    'status' => 'confirmed',
                    'confirmed_by' => $actor->id,
                    'confirmed_at' => now(),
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

    /** @param list<int> $receiptLineIds */
    public function createSupplement(User $actor, Order $source, string $date, array $receiptLineIds): Order
    {
        Gate::forUser($actor)->authorize('supplement', $source);
        Validator::make(['date' => $date, 'lines' => $receiptLineIds], [
            'date' => ['required', 'date_format:Y-m-d'], 'lines' => ['required', 'array', 'min:1'],
            'lines.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])->validate();

        return DB::transaction(function () use ($actor, $source, $date, $receiptLineIds): Order {
            $record = $this->lockOrder($source);
            if ($record->type !== 'purchase' || $record->supplement_of_id !== null
                || ! in_array($record->status, ['confirmed', 'fulfilled'], true)) {
                DocumentValues::fail('order', '請選擇有超量收料的原採購單。');
            }
            $received = InventoryDocumentLine::query()->whereKey($receiptLineIds)
                ->whereHas('document', fn ($q) => $q->where('order_id', $record->id)
                    ->where('type', 'receipt')->where('status', 'pending_post'))
                ->where('processing_status', 'pending')->whereIn('receipt_kind', ['defer', 'gift'])
                ->whereNull('supplement_order_line_id')->with('orderLine')->orderBy('id')->lockForUpdate()->get();
            if ($received->count() !== count($receiptLineIds)) {
                DocumentValues::fail('lines', '請選擇原單尚未處理且未建立補單的超量明細。');
            }

            $order = $this->saveDraft($actor, 'purchase', $record->supplier_id, $date,
                $received->map(fn ($line) => [
                    'product_id' => $line->product_id, 'quantity' => $line->quantity,
                    'unit_price' => $line->orderLine->unit_price,
                ])->all());
            $order->update(['supplement_of_id' => $record->id]);
            foreach ($received as $i => $line) {
                $line->update(['supplement_order_line_id' => $order->lines[$i]->id, 'receipt_kind' => 'defer']);
            }
            AuditLog::record($actor, 'order.supplement_created', $order, [
                'number' => $order->number, 'source_order' => $record->number, 'receipt_line_ids' => $received->modelKeys(),
            ]);

            return $order;
        }, 5);
    }

    private function lockOrder(Order $order): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    private function activeParty(string $type, int $partyId): Supplier
    {
        $party = Supplier::query();
        $party = $party->lockForUpdate()->find($partyId);

        if (! $party?->is_active) {
            DocumentValues::fail('party_id', '請選擇啟用中的供應商。');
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
