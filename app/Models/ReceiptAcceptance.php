<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ReceiptAcceptance extends Model
{
    protected $fillable = [
        'number', 'order_id', 'created_by', 'accepted_by', 'accepted_at',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptAcceptanceLine::class)->orderBy('id');
    }

    public function sourceReceipts(): Collection
    {
        return $this->loadMissing('lines.receiptLine.document')->lines
            ->map(fn (ReceiptAcceptanceLine $line) => $line->receiptLine->document)->unique('id')->values();
    }
}
