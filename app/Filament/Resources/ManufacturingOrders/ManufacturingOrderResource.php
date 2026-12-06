<?php

namespace App\Filament\Resources\ManufacturingOrders;

use App\Filament\Resources\ManufacturingOrders\Pages\CreateManufacturingOrder;
use App\Filament\Resources\ManufacturingOrders\Pages\EditManufacturingOrder;
use App\Filament\Resources\ManufacturingOrders\Pages\ListManufacturingOrders;
use App\Filament\Resources\ManufacturingOrders\Pages\ViewManufacturingOrder;
use App\Filament\Resources\WorkflowForm;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocumentLine;
use App\Models\ProductionProduct;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ManufacturingOrderResource extends Resource
{
    protected static ?string $model = ManufacturingOrder::class;

    protected static ?string $modelLabel = '製令單';

    protected static ?string $pluralModelLabel = '製令單';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|UnitEnum|null $navigationGroup = '生產';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 20;

    public const STATUS_LABELS = ['draft' => '草稿', 'confirmed' => '已確認', 'closed' => '已結案', 'void' => '已作廢'];

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return auth()->user()->hasRole('manager', 'warehouse') ? $query : $query->whereIn('status', ['confirmed', 'closed']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('製令資料')->columns(3)->columnSpanFull()->schema([
                Select::make('production_product_id')->label('製作產品')->searchable()->preload()->dynamicOptions(false)
                    ->options(fn (): array => self::productOptions())
                    ->getSearchResultsUsing(fn (string $search): array => self::productOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::productLabel($value))
                    ->required()->live()->afterStateUpdated(fn (Get $get, Set $set) => self::fillRecipe($get, $set)),
                WorkflowForm::decimal('quantity', 0.001)->label('製作數量')->required()->minValue(0.001)
                    ->live(onBlur: true)->afterStateUpdated(fn (Get $get, Set $set, mixed $old) => self::scaleCurrentLines($get, $set, $old)),
                DatePicker::make('document_date')->label('製令日期')->required()->default(today()),
            ]),
            self::linesRepeater()->helperText('依每件配方換算，可調整本張製令用料；後續配方修改不會改動此製令。'),
        ]);
    }

    public static function linesRepeater(): Repeater
    {
        return Repeater::make('lines')->label('預計用料')
            ->table([TableColumn::make('子件品號與品名'), TableColumn::make('預計數量')->width('12rem')])
            ->schema([WorkflowForm::product()->required(), WorkflowForm::decimal('quantity', 0.001)->label('預計數量')->required()->minValue(0.001)])
            ->reorderable(false)->minItems(1)->defaultItems(0)->addActionLabel('新增子件')->columnSpanFull();
    }

    private static function productOptions(?string $search = null): array
    {
        return ProductionProduct::query()->where('is_active', true)
            ->when(filled($search), fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereLike('code', "%{$search}%")->orWhereLike('name', "%{$search}%")))
            ->orderBy('code')->limit(30)->get()->mapWithKeys(fn (ProductionProduct $product): array => [$product->id => $product->code.' '.$product->name])->all();
    }

    private static function productLabel(mixed $value): ?string
    {
        $product = ProductionProduct::query()->find($value);

        return $product ? $product->code.' '.$product->name : null;
    }

    private static function fillRecipe(Get $get, Set $set): void
    {
        $quantity = $get('quantity');
        $product = ProductionProduct::query()->where('is_active', true)->find($get('production_product_id'));
        if (! $product || ! self::isPositiveQuantity($quantity)) {
            return;
        }
        $set('lines', $product->recipeLines->map(fn ($line): array => [
            'product_id' => $line->product_id,
            'quantity' => bcadd(bcmul($line->quantity, (string) $quantity, 6), '0.0005', 3),
        ])->all());
    }

    private static function scaleCurrentLines(Get $get, Set $set, mixed $old): void
    {
        $quantity = $get('quantity');
        if (! self::isPositiveQuantity($quantity)) {
            return;
        }
        $quantity = (string) $quantity;
        if (blank($old)) {
            self::fillRecipe($get, $set);

            return;
        }
        if (! self::isPositiveQuantity($old)) {
            return;
        }
        $lines = $get('lines') ?? [];
        if (! is_array($lines) || $lines === []) {
            return;
        }
        foreach ($lines as $line) {
            if (! is_array($line) || ! self::isPositiveQuantity($line['quantity'] ?? null)) {
                return;
            }
        }
        foreach ($lines as &$line) {
            $line['quantity'] = bcadd(bcdiv(bcmul((string) $line['quantity'], $quantity, 6), (string) $old, 7), '0.0005', 3);
        }
        $set('lines', $lines);
    }

    private static function isPositiveQuantity(mixed $value): bool
    {
        return (is_string($value) || is_int($value) || is_float($value))
            && preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,3})?$/D', (string) $value)
            && bccomp((string) $value, '0', 3) > 0;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('number')->label('製令單號')->searchable()->sortable(),
            TextColumn::make('production_code')->label('產品代號')->searchable(),
            TextColumn::make('production_name')->label('產品名稱')->searchable(),
            TextColumn::make('quantity')->label('製作數量')->suffix(fn (ManufacturingOrder $record): string => ' '.$record->production_unit),
            TextColumn::make('document_date')->label('製令日期')->date('Y-m-d')->sortable(),
            TextColumn::make('status')->label('狀態')->badge()->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state]),
        ])->defaultSort('id', 'desc')->filters([SelectFilter::make('status')->label('狀態')->options(self::STATUS_LABELS)])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('製令資料')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('number')->label('製令單號'),
                TextEntry::make('status')->label('狀態')->badge()->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state]),
                TextEntry::make('document_date')->label('製令日期')->date('Y-m-d'),
                TextEntry::make('production_code')->label('產品代號'), TextEntry::make('production_name')->label('產品名稱'),
                TextEntry::make('quantity')->label('製作數量')->suffix(fn (ManufacturingOrder $record): string => ' '.$record->production_unit),
                TextEntry::make('reason')->label('最近需求調整原因')->visible(fn (ManufacturingOrder $record): bool => filled($record->reason)),
            ]),
            RepeatableEntry::make('materialSummary')->label('用料比較')->state(fn (ManufacturingOrder $record): array => self::materialSummary($record))
                ->table([EntryColumn::make('品號'), EntryColumn::make('品名'), EntryColumn::make('單位'),
                    EntryColumn::make('預計用量'), EntryColumn::make('待發申請'), EntryColumn::make('已發料量'), EntryColumn::make('已退料量'), EntryColumn::make('淨領料量')])
                ->schema([TextEntry::make('sku'), TextEntry::make('name'), TextEntry::make('unit'), TextEntry::make('planned'),
                    TextEntry::make('pending'), TextEntry::make('issued'), TextEntry::make('returned'), TextEntry::make('net')])->columnSpanFull(),
        ]);
    }

    public static function materialSummary(ManufacturingOrder $order): array
    {
        $rows = [];
        foreach ($order->lines as $line) {
            $rows[$line->product_id] = ['sku' => $line->product_sku, 'name' => $line->product_name, 'unit' => $line->unit,
                'planned' => $line->quantity, 'pending' => '0.000', 'issued' => '0.000', 'returned' => '0.000', 'net' => '0.000'];
        }
        $actual = MaterialDocumentLine::query()->with('document')
            ->whereHas('document', fn (Builder $query) => $query->where('manufacturing_order_id', $order->id)->whereIn('status', ['submitted', 'posted']))->get();
        foreach ($actual as $line) {
            $rows[$line->product_id] ??= ['sku' => $line->product_sku, 'name' => $line->product_name, 'unit' => $line->unit,
                'planned' => '0.000', 'pending' => '0.000', 'issued' => '0.000', 'returned' => '0.000', 'net' => '0.000'];
            if ($line->document->status === 'submitted' && $line->document->type === 'issue') {
                $field = 'pending';
            } elseif ($line->document->status === 'posted') {
                $field = $line->document->type === 'issue' ? 'issued' : 'returned';
            } else {
                continue;
            }
            $rows[$line->product_id][$field] = bcadd($rows[$line->product_id][$field], $line->quantity, 3);
        }
        foreach ($rows as &$row) {
            $row['net'] = bcsub($row['issued'], $row['returned'], 3);
        }

        return array_values($rows);
    }

    public static function getPages(): array
    {
        return ['index' => ListManufacturingOrders::route('/'), 'create' => CreateManufacturingOrder::route('/create'),
            'view' => ViewManufacturingOrder::route('/{record}'), 'edit' => EditManufacturingOrder::route('/{record}/edit')];
    }
}
