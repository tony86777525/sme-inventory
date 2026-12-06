<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialDocumentLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'warehouse_id', 'issue_line_id', 'product_sku', 'product_name', 'unit', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(MaterialDocument::class, 'material_document_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function issueLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'issue_line_id');
    }
}
