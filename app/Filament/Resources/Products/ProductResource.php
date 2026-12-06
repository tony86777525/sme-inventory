<?php

namespace App\Filament\Resources\Products;

use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\Product;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $modelLabel = '子件';

    protected static ?string $pluralModelLabel = '子件';

    protected static string|UnitEnum|null $navigationGroup = '庫存';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('sku')->label('品號')->required()->maxLength(100)->unique(ignoreRecord: true),
            TextInput::make('name')->label('品名')->required()->maxLength(255),
            TextInput::make('unit')->label('庫存單位')->required()->maxLength(50),
            Toggle::make('is_active')->label('啟用')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sku')->label('品號')->searchable()->sortable(),
                TextColumn::make('name')->label('品名')->searchable()->sortable()->wrap(),
                TextColumn::make('unit')->label('庫存單位'),
                TextColumn::make('is_active')->label('狀態')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('狀態')->trueLabel('啟用')->falseLabel('停用'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->using(function (ManageProducts $livewire, Product $record, array $data): Product {
                    try {
                        $record->update($data);
                    } catch (ValidationException $exception) {
                        $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());

                        throw ValidationException::withMessages([
                            $schema->getStatePath().'.unit' => $exception->errors()['unit'],
                        ]);
                    }

                    return $record;
                }),
            ])
            ->defaultSort('sku');
    }

    public static function getPages(): array
    {
        return ['index' => ManageProducts::route('/')];
    }
}
