<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptAcceptanceLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'receipt_line_id', 'order_line_id', 'product_id', 'warehouse_id',
        'quantity', 'unit_price', 'amount', 'handling', 'supplement_order_id', 'supplement_acceptance_id',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => 'decimal:4', 'amount' => 'decimal:0'];
    }

    public function acceptance(): BelongsTo
    {
        return $this->belongsTo(ReceiptAcceptance::class, 'receipt_acceptance_id');
    }

    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(InventoryDocumentLine::class, 'receipt_line_id');
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplementOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'supplement_order_id');
    }

    public function supplementAcceptance(): BelongsTo
    {
        return $this->belongsTo(ReceiptAcceptance::class, 'supplement_acceptance_id');
    }

    public function postsInventory(): bool
    {
        return in_array($this->handling, ['normal', 'gift', 'increase', 'supplement'], true);
    }

    public function scopePosting(Builder $query): Builder
    {
        return $query->whereIn('handling', ['normal', 'gift', 'increase', 'supplement']);
    }
}
