<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Order extends Model
{
    protected $fillable = [
        'number', 'type', 'status', 'order_date', 'supplier_id',
        'party_name', 'created_by', 'confirmed_at', 'confirmed_by',
        'closed_at', 'closed_by', 'close_reason', 'voided_at', 'voided_by', 'void_reason',
        'supplement_of_id',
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

    public function supplementOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supplement_of_id');
    }

    public function supplements(): HasMany
    {
        return $this->hasMany(self::class, 'supplement_of_id');
    }

    /** @return Collection<int, string> */
    public function confirmedReceiptQuantities(bool $lock = false): Collection
    {
        if ($this->supplement_of_id !== null) {
            return InventoryDocumentLine::query()
                ->where('processing_status', 'pending')
                ->whereHas('supplementOrderLine', fn (Builder $query) => $query->where('order_id', $this->id))
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())
                ->pluck('quantity', 'supplement_order_line_id');
        }

        $receipts = $this->inventoryDocuments()
            ->where('type', 'receipt')
            ->where('status', InventoryDocument::PENDING_POST)
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get(['id']);
        $lines = InventoryDocumentLine::query()
            ->whereIn('inventory_document_id', $receipts->modelKeys())
            ->where('processing_status', 'pending')->where('receipt_kind', 'normal')
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get(['order_line_id', 'quantity']);

        return $lines->groupBy('order_line_id')->map(fn (Collection $group): string => $group->reduce(
            fn (string $total, InventoryDocumentLine $line): string => bcadd($total, $line->quantity, 3),
            '0.000',
        ));
    }

    public function scopeAwaitingAcceptance(Builder $query): Builder
    {
        $pending = fn ($line) => $line->where('processing_status', 'pending')
            ->whereHas('document', fn ($doc) => $doc->where('status', InventoryDocument::PENDING_POST));

        return $query->where('type', 'purchase')->whereIn('status', ['confirmed', 'fulfilled'])
            ->where(fn ($q) => $q->whereHas('lines.receiptLines', fn ($line) => $pending($line)
                ->whereNull('supplement_order_line_id')->whereIn('receipt_kind', ['normal', 'gift']))
                ->orWhereHas('lines.supplementReceiptLine', $pending));
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::get(fn (): string => $this->lines->reduce(
            fn (string $total, OrderLine $line): string => bcadd($total, $line->amount, 0),
            '0',
        ));
    }
}
