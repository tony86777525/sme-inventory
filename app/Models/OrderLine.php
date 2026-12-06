<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OrderLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id', 'product_sku', 'product_name', 'unit', 'quantity',
        'unit_price', 'amount', 'processed_quantity', 'closed_quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:4',
            'amount' => 'decimal:0',
            'processed_quantity' => 'decimal:3',
            'closed_quantity' => 'decimal:3',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function receiptLines(): HasMany
    {
        return $this->hasMany(InventoryDocumentLine::class);
    }

    public function supplementReceiptLine(): HasOne
    {
        return $this->hasOne(InventoryDocumentLine::class, 'supplement_order_line_id');
    }

    protected function giftQuantity(): Attribute
    {
        return Attribute::get(fn (): string => bcadd('0', (string) ReceiptAcceptanceLine::query()
            ->where('order_line_id', $this->id)->where('handling', 'gift')
            ->whereHas('acceptance', fn ($q) => $q->whereNull('reversed_at'))->sum('quantity'), 3));
    }

    protected function remainingQuantity(): Attribute
    {
        return Attribute::get(fn (): string => $this->closed_quantity === null
            ? bcsub($this->quantity, $this->processed_quantity, 3)
            : '0.000');
    }
}
