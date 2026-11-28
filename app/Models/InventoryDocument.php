<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryDocument extends Model
{
    public const PENDING_POST = 'pending_post';

    protected $fillable = [
        'number', 'type', 'status', 'document_date', 'order_id', 'warehouse_id', 'reason',
        'receipt_acceptance_id', 'created_by', 'posted_at', 'posted_by', 'reversed_at', 'reversed_by', 'reversal_of_id',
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

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function readyToPost(): bool
    {
        return $this->status === ($this->type === 'receipt' ? self::PENDING_POST : 'draft');
    }

    public function canBeVoided(): bool
    {
        return $this->status === 'draft'
            || ($this->type === 'receipt' && $this->status === self::PENDING_POST);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryDocumentLine::class)->orderBy('id');
    }

    public function acceptance(): BelongsTo
    {
        return $this->belongsTo(ReceiptAcceptance::class, 'receipt_acceptance_id');
    }

    public function legacyAcceptance(): HasOne
    {
        return $this->hasOne(ReceiptAcceptance::class, 'receipt_id');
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
