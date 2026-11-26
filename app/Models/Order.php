<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'number', 'type', 'status', 'order_date', 'customer_id', 'supplier_id',
        'party_name', 'created_by', 'confirmed_at', 'confirmed_by',
        'closed_at', 'closed_by', 'close_reason', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'confirmed_at' => 'datetime',
            'closed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('id');
    }

    public function inventoryDocuments(): HasMany
    {
        return $this->hasMany(InventoryDocument::class);
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::get(fn (): string => $this->lines->reduce(
            fn (string $total, OrderLine $line): string => bcadd($total, $line->amount, 0),
            '0',
        ));
    }
}
