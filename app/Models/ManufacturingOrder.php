<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManufacturingOrder extends Model
{
    protected $fillable = ['number', 'status', 'document_date', 'production_product_id', 'production_code', 'production_name', 'production_unit', 'quantity', 'created_by', 'confirmed_at', 'confirmed_by', 'closed_at', 'closed_by', 'reason'];

    protected function casts(): array
    {
        return ['document_date' => 'date', 'quantity' => 'decimal:3', 'confirmed_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function productionProduct(): BelongsTo
    {
        return $this->belongsTo(ProductionProduct::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ManufacturingOrderLine::class)->orderBy('id');
    }

    public function materialDocuments(): HasMany
    {
        return $this->hasMany(MaterialDocument::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function remainingLines(): array
    {
        return $this->lines()->get()->map(function (ManufacturingOrderLine $line): array {
            $issued = MaterialDocumentLine::query()->where('product_id', $line->product_id)->whereHas('document', fn ($q) => $q->where('manufacturing_order_id', $this->id)->where('status', 'posted')->where('type', 'issue'))->sum('quantity');
            $returned = MaterialDocumentLine::query()->where('product_id', $line->product_id)->whereHas('document', fn ($q) => $q->where('manufacturing_order_id', $this->id)->where('status', 'posted')->where('type', 'return'))->sum('quantity');
            $remaining = bcsub($line->quantity, bcsub((string) $issued, (string) $returned, 3), 3);

            return ['product_id' => $line->product_id, 'quantity' => bccomp($remaining, '0', 3) > 0 ? $remaining : '0.000', 'warehouse_id' => null];
        })->filter(fn ($line) => bccomp($line['quantity'], '0', 3) > 0)->values()->all();
    }
}
