<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ReceiptAcceptance extends Model
{
    protected $fillable = [
        'number', 'receipt_id', 'order_id', 'created_by', 'accepted_by', 'accepted_at',
        'comparison', 'review_fingerprint', 'reversed_at',
    ];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime', 'reversed_at' => 'datetime', 'comparison' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(InventoryDocument::class, 'receipt_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(InventoryDocument::class);
    }

    public function sourceReceipts(): Collection
    {
        return $this->receipt_id === null ? $this->receipts : collect([$this->receipt]);
    }

    public static function comparisonFingerprint(array $comparison): string
    {
        return hash('sha256', json_encode($comparison, JSON_THROW_ON_ERROR));
    }
}
