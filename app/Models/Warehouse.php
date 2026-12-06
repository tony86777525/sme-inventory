<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    public const DEFAULT_CODE = 'DEFAULT';

    protected $fillable = ['code', 'name', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public static function defaultId(): ?int
    {
        return self::query()->where('is_active', true)
            ->orderByRaw('case when code = ? then 0 else 1 end', [self::DEFAULT_CODE])
            ->orderBy('id')->value('id');
    }

    public static function options(bool $activeOnly = true): array
    {
        return self::query()
            ->when($activeOnly, fn (Builder $query) => $query->where('is_active', true))
            ->orderBy('code')
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn (Warehouse $warehouse): array => [$warehouse->id => "{$warehouse->name}（{$warehouse->code}）"])
            ->all();
    }
}
