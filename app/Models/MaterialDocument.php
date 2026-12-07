<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaterialDocument extends Model
{
    protected $fillable = ['number', 'type', 'status', 'document_date', 'manufacturing_order_id', 'return_of_id', 'created_by', 'submitted_at', 'posted_at', 'posted_by', 'returned_reason', 'reason', 'reversed_at', 'reversed_by', 'reversal_reason'];

    protected function casts(): array
    {
        return ['document_date' => 'date', 'submitted_at' => 'datetime', 'posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function manufacturingOrder(): BelongsTo
    {
        return $this->belongsTo(ManufacturingOrder::class);
    }

    public function returnOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'return_of_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(self::class, 'return_of_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MaterialDocumentLine::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function returnableLines(): array
    {
        if ($this->type !== 'issue' || $this->status !== 'posted') {
            return [];
        }

        return $this->lines()->get()->map(function (MaterialDocumentLine $line): array {
            $returned = MaterialDocumentLine::query()->where('issue_line_id', $line->id)->whereHas('document', fn ($q) => $q->where('type', 'return')->where('status', 'posted'))->sum('quantity');

            return ['issue_line_id' => $line->id, 'product_id' => $line->product_id, 'warehouse_id' => $line->warehouse_id, 'quantity' => bcsub($line->quantity, (string) $returned, 3)];
        })->filter(fn ($line) => bccomp($line['quantity'], '0', 3) > 0)->values()->all();
    }
}
