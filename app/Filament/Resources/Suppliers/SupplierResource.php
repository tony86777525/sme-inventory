<?php

namespace App\Filament\Resources\Suppliers;

use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Resources\TradingPartnerResource;
use App\Models\Supplier;
use BackedEnum;
use UnitEnum;

class SupplierResource extends TradingPartnerResource
{
    protected static ?string $model = Supplier::class;

    protected static ?string $modelLabel = '供應商';

    protected static ?string $pluralModelLabel = '供應商';

    protected static string|UnitEnum|null $navigationGroup = '採購';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?int $navigationSort = 30;

    public static function getPages(): array
    {
        return ['index' => ManageSuppliers::route('/')];
    }
}
