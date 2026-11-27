<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class ReceiptAcceptance extends Model
{
    protected $fillable = ['number', 'receipt_id', 'created_by', 'accepted_by', 'accepted_at', 'comparison'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime', 'comparison' => 'array'];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(InventoryDocument::class, 'receipt_id');
    }

    public function currentComparison(): array
    {
        return self::compareLines($this->receipt->lines, $this->receipt->order->lines->keyBy('id'));
    }

    public static function comparisonFingerprint(array $comparison): string
    {
        return hash('sha256', json_encode($comparison, JSON_THROW_ON_ERROR));
    }

    public static function compareLines(Collection $receiptLines, Collection $orderLines): array
    {
        return $receiptLines->map(function (InventoryDocumentLine $line) use ($orderLines): array {
            $source = $orderLines->get($line->order_line_id);

            return [
                'product' => $line->product_sku.' '.$line->product_name,
                'unit' => $line->unit,
                'ordered' => $source?->quantity,
                'processed' => $source?->processed_quantity,
                'remaining' => $source?->remaining_quantity,
                'received' => $line->quantity,
            ];
        })->values()->all();
    }
}
