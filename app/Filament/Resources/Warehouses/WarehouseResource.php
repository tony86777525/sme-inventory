<?php

namespace App\Filament\Resources\Warehouses;

use App\Filament\Resources\Warehouses\Pages\ManageWarehouses;
use App\Models\Warehouse;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class WarehouseResource extends Resource
{
    protected static ?string $model = Warehouse::class;

    protected static ?string $modelLabel = '倉別';

    protected static ?string $pluralModelLabel = '倉別';

    protected static string|UnitEnum|null $navigationGroup = '庫存';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 35;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label('倉別代碼')->required()->maxLength(50)->unique(ignoreRecord: true)
                ->disabled(fn (?Warehouse $record): bool => $record?->code === Warehouse::DEFAULT_CODE),
            TextInput::make('name')->label('名稱')->required()->maxLength(100),
            Toggle::make('is_active')->label('啟用')->default(true)
                ->disabled(fn (?Warehouse $record): bool => $record?->code === Warehouse::DEFAULT_CODE),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label('倉別代碼')->searchable()->sortable(),
                TextColumn::make('name')->label('名稱')->searchable(),
                TextColumn::make('is_active')->label('狀態')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->defaultSort('code')
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWarehouses::route('/')];
    }
}
