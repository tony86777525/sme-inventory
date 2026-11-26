<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryDocument extends Model
{
    protected $fillable = [
        'number', 'type', 'status', 'document_date', 'order_id', 'reason',
        'created_by', 'posted_at', 'posted_by', 'reversed_at', 'reversed_by', 'reversal_of_id',
    ];

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryDocumentLine::class)->orderBy('id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->lines->reduce(
            fn (?string $total, InventoryDocumentLine $line): ?string => $line->amount === null
                ? $total
                : bcadd($total ?? '0', $line->amount, 0),
        ));
    }
}
