<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryMovement extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id', 'warehouse_id', 'inventory_document_line_id', 'receipt_acceptance_line_id', 'material_document_line_id', 'quantity', 'posted_at', 'user_id', 'reversal_of_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'posted_at' => 'datetime',
        ];
    }

    public function documentLine(): BelongsTo
    {
        return $this->belongsTo(InventoryDocumentLine::class, 'inventory_document_line_id');
    }

    public function acceptanceLine(): BelongsTo
    {
        return $this->belongsTo(ReceiptAcceptanceLine::class, 'receipt_acceptance_line_id');
    }

    public function materialLine(): BelongsTo
    {
        return $this->belongsTo(MaterialDocumentLine::class, 'material_document_line_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }
}
