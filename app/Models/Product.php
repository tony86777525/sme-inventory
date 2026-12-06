<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

#[Fillable(['sku', 'name', 'unit', 'is_active'])]
class Product extends Model
{
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function performInsert(Builder $query): bool
    {
        return $this->getConnection()->transaction(function () use ($query): bool {
            if (! parent::performInsert($query)) {
                return false;
            }

            $warehouseId = Warehouse::defaultId();
            if ($warehouseId !== null) {
                $this->stockBalances()->create(['warehouse_id' => $warehouseId, 'quantity' => '0.000']);
            }

            return true;
        });
    }

    protected function performUpdate(Builder $query): bool
    {
        if (! $this->isDirty('unit')) {
            return parent::performUpdate($query);
        }

        return $this->getConnection()->transaction(function () use ($query): bool {
            $product = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($product->unit !== $this->unit && (
                OrderLine::query()->where('product_id', $product->id)->sharedLock()->first(['id'])
                || InventoryDocumentLine::query()->where('product_id', $product->id)->sharedLock()->first(['id'])
                || ProductionRecipeLine::query()->where('product_id', $product->id)->sharedLock()->first(['id'])
                || ManufacturingOrderLine::query()->where('product_id', $product->id)->sharedLock()->first(['id'])
                || MaterialDocumentLine::query()->where('product_id', $product->id)->sharedLock()->first(['id'])
            )) {
                throw ValidationException::withMessages(['unit' => '子件已有單據紀錄，請保留原庫存單位。']);
            }

            return parent::performUpdate($query);
        }, attempts: 5);
    }

    public function stockBalance(): HasOne
    {
        return $this->hasOne(StockBalance::class)->where('warehouse_id', Warehouse::defaultId());
    }

    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }
}
