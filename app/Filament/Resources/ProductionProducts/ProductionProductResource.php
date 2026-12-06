<?php

namespace App\Filament\Resources\ProductionProducts;

use App\Filament\Resources\ProductionProducts\Pages\CreateProductionProduct;
use App\Filament\Resources\ProductionProducts\Pages\EditProductionProduct;
use App\Filament\Resources\ProductionProducts\Pages\ListProductionProducts;
use App\Filament\Resources\ProductionProducts\Pages\ViewProductionProduct;
use App\Filament\Resources\WorkflowForm;
use App\Models\ProductionProduct;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

class ProductionProductResource extends Resource
{
    protected static ?string $model = ProductionProduct::class;

    protected static ?string $modelLabel = '製作產品與配方';

    protected static ?string $pluralModelLabel = '製作產品與配方';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|UnitEnum|null $navigationGroup = '生產';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('製作產品')->columns(3)->columnSpanFull()->schema([
                TextInput::make('code')->label('產品代號')->required()->maxLength(100)->unique(ignoreRecord: true),
                TextInput::make('name')->label('產品名稱')->required()->maxLength(255),
                TextInput::make('unit')->label('製作單位')->required()->maxLength(50),
                Toggle::make('is_active')->label('啟用')->default(true),
            ]),
            Repeater::make('lines')->label('每製作 1 件的原料配方')
                ->helperText('用量以子件庫存單位填寫；本次不管理製作產品的成品庫存。')
                ->table([TableColumn::make('子件品號與品名'), TableColumn::make('每件用量')->width('12rem')])
                ->schema([WorkflowForm::product()->required(), WorkflowForm::decimal('quantity', 0.001)->label('每件用量')->required()->minValue(0.001)])
                ->reorderable(false)->minItems(1)->defaultItems(1)->addActionLabel('新增子件')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label('產品代號')->searchable()->sortable(),
            TextColumn::make('name')->label('產品名稱')->searchable(),
            TextColumn::make('unit')->label('單位'),
            TextColumn::make('is_active')->label('狀態')->badge()->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用'),
        ])->defaultSort('code')->filters([TernaryFilter::make('is_active')->label('啟用')])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('製作產品')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('code')->label('產品代號'), TextEntry::make('name')->label('產品名稱'),
                TextEntry::make('unit')->label('製作單位'),
                TextEntry::make('is_active')->label('狀態')->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用'),
            ]),
            RepeatableEntry::make('recipeLines')->label('每製作 1 件的原料配方')
                ->table([EntryColumn::make('品號'), EntryColumn::make('品名'), EntryColumn::make('每件用量'), EntryColumn::make('單位')])
                ->schema([TextEntry::make('product.sku'), TextEntry::make('product.name'), TextEntry::make('quantity'), TextEntry::make('product.unit')])->columnSpanFull(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListProductionProducts::route('/'), 'create' => CreateProductionProduct::route('/create'),
            'view' => ViewProductionProduct::route('/{record}'), 'edit' => EditProductionProduct::route('/{record}/edit')];
    }
}
