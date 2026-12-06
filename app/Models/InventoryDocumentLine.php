<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryDocumentLine extends Model
{
    public const RECEIPT_HANDLING_LABELS = [
        'normal' => '一般',
        'gift' => '超量（預設贈品）',
    ];

    public $timestamps = false;

    protected $fillable = [
        'order_line_id', 'product_id', 'product_sku', 'product_name', 'unit',
        'quantity', 'unit_price', 'amount', 'receipt_kind', 'suggested_handling', 'processing_status', 'supplement_order_line_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:4',
            'amount' => 'decimal:0',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(InventoryDocument::class, 'inventory_document_id');
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplementOrderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class, 'supplement_order_line_id');
    }

    public function acceptanceLines(): HasMany
    {
        return $this->hasMany(ReceiptAcceptanceLine::class, 'receipt_line_id');
    }

    public function scopeEligibleForAcceptance(Builder $query, Order $order): Builder
    {
        $query->where('processing_status', 'pending')
            ->whereHas('document', fn ($doc) => $doc->where('type', 'receipt')->where('status', InventoryDocument::PENDING_POST));

        if ($order->supplement_of_id !== null) {
            return $query->whereHas('supplementOrderLine', fn ($line) => $line->where('order_id', $order->id));
        }

        return $query->whereHas('orderLine', fn ($line) => $line->where('order_id', $order->id))
            ->whereNull('supplement_order_line_id')->whereIn('receipt_kind', ['normal', 'gift']);
    }

    public function movement(): HasOne
    {
        return $this->hasOne(InventoryMovement::class);
    }
}
