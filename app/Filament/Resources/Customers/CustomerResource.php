<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\TradingPartnerResource;
use App\Models\Customer;
use BackedEnum;
use UnitEnum;

class CustomerResource extends TradingPartnerResource
{
    protected static ?string $model = Customer::class;

    protected static ?string $modelLabel = '客戶';

    protected static ?string $pluralModelLabel = '客戶';

    protected static string|UnitEnum|null $navigationGroup = '銷售';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 30;

    public static function getPages(): array
    {
        return ['index' => ManageCustomers::route('/')];
    }
}
