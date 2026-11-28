<?php

namespace App\Filament\Resources\InventoryDocuments;

use App\Filament\Resources\InventoryDocuments\Pages\CreateInventoryDocument;
use App\Filament\Resources\InventoryDocuments\Pages\EditInventoryDocument;
use App\Filament\Resources\InventoryDocuments\Pages\ListInventoryDocuments;
use App\Filament\Resources\InventoryDocuments\Pages\ViewInventoryDocument;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Warehouse;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class InventoryDocumentResource extends Resource
{
    protected static ?string $model = InventoryDocument::class;

    protected static ?string $modelLabel = '庫存單據';

    protected static ?string $pluralModelLabel = '庫存單據';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|\UnitEnum|null $navigationGroup = '庫存';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public const TYPES = [
        'receipt' => '收料單',
        'shipment' => '出貨單',
        'opening' => '期初開帳',
        'adjustment' => '庫存調整',
        'reversal' => '沖銷單',
    ];

    public const STATUS_LABELS = [
        'draft' => '草稿',
        InventoryDocument::PENDING_POST => '待驗收',
        'posted' => '已過帳',
        'reversed' => '已沖銷',
        'void' => '已作廢',
    ];

    public static function viewableTypes(): array
    {
        return array_values(array_filter(array_keys(self::TYPES), fn (string $type): bool => Gate::allows('viewType', [InventoryDocument::class, $type])));
    }

    public static function creatableTypes(): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => $type !== 'reversal' && Gate::allows('create', [InventoryDocument::class, $type]), ARRAY_FILTER_USE_KEY);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('type', static::viewableTypes());
    }

    public static function canEdit(Model $record): bool
    {
        return $record->status === 'draft' && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('單據資料')->columns(['sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                Select::make('type')
                    ->label('類型')
                    ->options(self::TYPES)
                    ->default(fn ($livewire): ?string => $livewire instanceof CreateInventoryDocument ? $livewire->documentType : null)
                    ->disableOptionWhen(fn (string $value, $livewire): bool => $livewire instanceof CreateInventoryDocument
                        && ($value !== $livewire->documentType || ! isset(static::creatableTypes()[$value])))
                    ->disabled(fn (?InventoryDocument $record): bool => $record !== null)
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('order_id', null);
                        $set('lines', []);
                    })
                    ->required(),
                DatePicker::make('document_date')->label('單據日期')->default(today())->required(),
                Select::make('warehouse_id')
                    ->label('倉別')
                    ->options(fn (): array => Warehouse::options())
                    ->default(fn (): int => Warehouse::defaultId())
                    ->required(),
                Select::make('order_id')
                    ->label('來源訂單')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search, Get $get, ?InventoryDocument $record): array => static::sourceOrders($get('type'), $record)
                        ->where('status', 'confirmed')
                        ->when($get('type') === 'receipt', fn (Builder $query) => $query
                            ->whereHas('lines', fn (Builder $lines) => static::receivableLines($lines)))
                        ->where(fn (Builder $query) => $query
                            ->whereLike('number', "%{$search}%")
                            ->orWhereLike('party_name', "%{$search}%"))
                        ->latest('order_date')
                        ->limit(30)
                        ->get(['id', 'number', 'party_name'])
                        ->mapWithKeys(fn (Order $order): array => [$order->id => "{$order->number} {$order->party_name}"])
                        ->all())
                    ->getOptionLabelUsing(function ($value, Get $get, ?InventoryDocument $record): ?string {
                        $order = static::findSourceOrder($get('type'), $value, document: $record);

                        return $order ? "{$order->number} {$order->party_name}" : null;
                    })
                    ->visible(fn (Get $get): bool => static::usesOrder($get('type')))
                    ->disabled(fn (?InventoryDocument $record): bool => $record !== null)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                        $order = $state ? static::findSourceOrder($get('type'), $state, pendingOnly: true) : null;
                        $set('lines', $order ? static::remainingLines($order) : []);
                    }),
                Textarea::make('reason')
                    ->label(fn (Get $get): string => $get('type') === 'receipt' ? '退回超量備註' : '原因')
                    ->visible(fn (Get $get): bool => in_array($get('type'), ['receipt', 'opening', 'adjustment'], true))
                    ->required(fn (Get $get): bool => $get('type') === 'adjustment')
                    ->maxLength(1000)
                    ->columnSpanFull(),
            ]),
            Repeater::make('lines')
                ->label('品項')
                ->schema(fn (Get $get): array => [
                    static::usesOrder($get('type'))
                        ? static::orderLineSelector()
                        : WorkflowForm::product(activeOnly: $get('type') !== 'adjustment')->required(),
                    WorkflowForm::decimal('quantity', 0.001)
                        ->label('數量')
                        ->minValue(fn (Get $get): ?float => $get('../../type') === 'adjustment' ? null : 0.001)
                        ->required(),
                ])
                ->table([
                    TableColumn::make('品號與品名')->markAsRequired(),
                    TableColumn::make('數量')->markAsRequired()->width('10rem'),
                ])
                ->visible(fn (Get $get): bool => filled($get('type'))
                    && (! static::usesOrder($get('type')) || filled($get('order_id'))))
                ->helperText(fn (Get $get): ?string => match ($get('type')) {
                    'receipt' => '請留下本次實收的品項並填寫數量。採購單收齊後，由採購將各批一起驗收入庫。',
                    'shipment' => '請留下本次處理的品項並填寫數量。您可以分批建立與過帳。',
                    'adjustment' => '增加庫存填正數，減少庫存填負數。',
                    default => null,
                })
                ->defaultItems(0)
                ->addActionLabel('新增品項')
                ->reorderable(false)
                ->minItems(1)
                ->columnSpanFull(),
        ]);
    }

    private static function orderLineSelector(): Select
    {
        return Select::make('order_line_id')
            ->label('來源品項')
            ->searchable()
            ->getSearchResultsUsing(function (string $search, Get $get, ?InventoryDocument $record): array {
                $order = static::findSourceOrder($get('../../type'), $get('../../order_id'), document: $record);

                $pending = $order?->type === 'purchase' ? $order->confirmedReceiptQuantities() : collect();

                return $order ? $order->lines()
                    ->whereColumn('quantity', '>', 'processed_quantity')
                    ->when($order->type === 'purchase', fn (Builder $query) => static::receivableLines($query))
                    ->where(fn (Builder $query) => $query
                        ->whereLike('product_sku', "%{$search}%")
                        ->orWhereLike('product_name', "%{$search}%"))
                    ->limit(30)
                    ->get()
                    ->mapWithKeys(fn (OrderLine $line): array => [$line->id => static::lineLabel($line, $pending->get($line->id))])
                    ->all() : [];
            })
            ->getOptionLabelUsing(function ($value, Get $get, ?InventoryDocument $record): ?string {
                $order = static::findSourceOrder($get('../../type'), $get('../../order_id'), document: $record);
                $line = $order?->lines()->find($value);

                return $line ? static::lineLabel($line, $order->type === 'purchase'
                    ? $order->confirmedReceiptQuantities()->get($line->id) : null) : null;
            })
            ->required();
    }

    private static function lineLabel(OrderLine $line, ?string $pending): string
    {
        $remaining = bcsub($line->remaining_quantity, $pending ?? '0', 3);

        return "{$line->product_sku} {$line->product_name} · 尚可處理 {$remaining} {$line->unit}";
    }

    private static function receivableLines(Builder $lines): Builder
    {
        $pending = InventoryDocumentLine::query()->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('inventory_document_lines.order_line_id', 'order_lines.id')
            ->whereHas('document', fn (Builder $query) => $query->where('type', 'receipt')
                ->where('status', InventoryDocument::PENDING_POST));

        return $lines->whereRaw(
            'order_lines.quantity > order_lines.processed_quantity + ('.$pending->toSql().')',
            $pending->getBindings(),
        );
    }

    public static function usesOrder(mixed $type): bool
    {
        return in_array($type, ['receipt', 'shipment'], true);
    }

    private static function sourceOrders(mixed $type, ?InventoryDocument $document = null): Builder
    {
        $type = $document?->type ?? $type;
        $query = OrderResource::getEloquentQuery();

        $allowed = $document ? static::canEdit($document) : static::usesOrder($type)
            && Gate::allows('create', [InventoryDocument::class, $type]);

        if (! $allowed) {
            return $query->whereRaw('1 = 0');
        }

        if ($document) {
            $query->whereKey($document->order_id);
        }

        return match ($type) {
            'receipt' => $query->where('type', 'purchase'),
            'shipment' => $query->where('type', 'sales'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public static function findSourceOrder(mixed $type, mixed $id, bool $pendingOnly = false, ?InventoryDocument $document = null): ?Order
    {
        if (! (is_int($id) || (is_string($id) && ctype_digit($id)))) {
            return null;
        }

        return static::sourceOrders($type, $document)
            ->when($pendingOnly, fn (Builder $query) => $query->where('status', 'confirmed'))
            ->find($id);
    }

    public static function remainingLines(Order $order): array
    {
        $pending = $order->type === 'purchase' ? $order->confirmedReceiptQuantities() : collect();

        return $order->lines()
            ->whereColumn('quantity', '>', 'processed_quantity')
            ->get()
            ->map(fn (OrderLine $line): array => [
                'order_line_id' => $line->getKey(),
                'quantity' => bcsub($line->remaining_quantity, $pending->get($line->id, '0'), 3),
            ])
            ->filter(fn (array $line): bool => bccomp($line['quantity'], '0', 3) > 0)
            ->values()->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label('單號')->searchable()->sortable(),
                TextColumn::make('type')->label('類型')->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
                TextColumn::make('order.number')->label('來源訂單')->searchable(),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('document_date')->label('單據日期')->date('Y-m-d')->sortable(),
                TextColumn::make('status')->label('狀態')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => static::statusColor($state)),
            ])
            ->defaultSort('document_date', 'desc')
            ->filters([
                SelectFilter::make('type')->label('類型')->options(fn (): array => array_intersect_key(
                    self::TYPES,
                    array_flip(static::viewableTypes()),
                )),
                SelectFilter::make('status')->label('狀態')->options(self::STATUS_LABELS),
                SelectFilter::make('warehouse_id')->label('倉別')->options(fn (): array => Warehouse::options(activeOnly: false)),
                WorkflowForm::dateRange('document_date'),
                WorkflowForm::productFilter(),
            ])
            ->searchPlaceholder('搜尋單號或來源訂單')
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('單據資料')->columns(['sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                TextEntry::make('number')->label('單號'),
                TextEntry::make('type')->label('類型')->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
                TextEntry::make('status')->label('狀態')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('document_date')->label('單據日期')->date('Y-m-d'),
                TextEntry::make('warehouse.name')->label('倉別'),
                TextEntry::make('order.number')->label('來源訂單')
                    ->visible(fn (InventoryDocument $record): bool => $record->order_id !== null)
                    ->url(fn (InventoryDocument $record): ?string => $record->order && Gate::allows('view', $record->order)
                        ? OrderResource::getUrl('view', ['record' => $record->order])
                        : null),
                TextEntry::make('posted_at')->label('過帳時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (InventoryDocument $record): bool => $record->posted_at !== null),
                TextEntry::make('reversed_at')->label('沖銷時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (InventoryDocument $record): bool => $record->reversed_at !== null),
                TextEntry::make('original.number')->label('原單')
                    ->visible(fn (InventoryDocument $record): bool => $record->reversal_of_id !== null)
                    ->url(fn (InventoryDocument $record): ?string => $record->original && Gate::allows('view', $record->original)
                        ? static::getUrl('view', ['record' => $record->original])
                        : null),
                TextEntry::make('reversal.number')->label('沖銷單')
                    ->visible(fn (InventoryDocument $record): bool => $record->status === 'reversed'
                        && Gate::allows('viewType', [InventoryDocument::class, 'reversal']))
                    ->url(fn (InventoryDocument $record): ?string => $record->reversal && Gate::allows('view', $record->reversal)
                        ? static::getUrl('view', ['record' => $record->reversal])
                        : null),
                TextEntry::make('reason')->label(fn (InventoryDocument $record): string => $record->type === 'receipt' ? '退回超量備註' : '原因')
                    ->visible(fn (InventoryDocument $record): bool => filled($record->reason))
                    ->columnSpanFull(),
                TextEntry::make('total_amount')->label('未稅合計')->suffix(' 元')
                    ->visible(fn (InventoryDocument $record): bool => Gate::allows('viewPrices', $record)
                        && $record->total_amount !== null),
            ]),
            RepeatableEntry::make('lines')
                ->label('品項')
                ->columns(['sm' => 2, 'lg' => 4])
                ->schema(fn (InventoryDocument $record): array => [
                    TextEntry::make('product_sku')->label('品號'),
                    TextEntry::make('product_name')->label('品名'),
                    TextEntry::make('unit')->label('單位'),
                    TextEntry::make('quantity')->label('數量'),
                    TextEntry::make('unit_price')->label('未稅單價')
                        ->visible(Gate::allows('viewPrices', $record) && $record->total_amount !== null),
                    TextEntry::make('amount')->label('未稅金額')->suffix(' 元')
                        ->visible(Gate::allows('viewPrices', $record) && $record->total_amount !== null),
                ])
                ->columnSpanFull(),
        ]);
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            'posted' => 'success',
            InventoryDocument::PENDING_POST, 'reversed' => 'warning',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryDocuments::route('/'),
            'create' => CreateInventoryDocument::route('/create'),
            'view' => ViewInventoryDocument::route('/{record}'),
            'edit' => EditInventoryDocument::route('/{record}/edit'),
        ];
    }
}
