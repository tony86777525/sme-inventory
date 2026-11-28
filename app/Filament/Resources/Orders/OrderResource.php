<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\WorkflowForm;
use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Supplier;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Navigation\NavigationItem;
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

use function Filament\Support\original_request;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $modelLabel = '訂單';

    protected static ?string $pluralModelLabel = '訂單';

    protected static ?string $recordTitleAttribute = 'number';

    public const TYPES = [
        'purchase' => '採購單',
        'sales' => '銷售訂單',
    ];

    public const STATUS_LABELS = [
        'draft' => '草稿',
        'confirmed' => '待履約',
        'fulfilled' => '已履約',
        'closed' => '已結清',
        'void' => '已作廢',
    ];

    public const SUPPLEMENT_LABELS = [
        Order::PAID_SUPPLEMENT => '一般補單',
        Order::GIFT_SUPPLEMENT => '零元贈品補單',
    ];

    public static function getNavigationItems(): array
    {
        if (! static::canViewAny()) {
            return [];
        }

        $items = [];

        foreach (static::viewableTypes() as $type) {
            $items[] = NavigationItem::make(self::TYPES[$type])
                ->key(static::class.'.'.$type)
                ->group($type === 'purchase' ? '採購' : '銷售')
                ->icon($type === 'purchase' ? 'heroicon-o-shopping-cart' : 'heroicon-o-clipboard-document-list')
                ->url(static::getUrl('index', ['tab' => $type]))
                ->activeWhen(fn (): bool => original_request()->routeIs(static::getRouteBaseName().'.index')
                    && (original_request()->query('tab') ?? static::viewableTypes()[0] ?? null) === $type);
        }

        return $items;
    }

    public static function viewableTypes(): array
    {
        return array_values(array_filter(array_keys(self::TYPES), fn (string $type): bool => Gate::allows('viewType', [Order::class, $type])));
    }

    public static function creatableTypes(): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => Gate::allows('create', [Order::class, $type]), ARRAY_FILTER_USE_KEY);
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
            Section::make('訂單資料')->columns(['sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                Select::make('type')
                    ->label('類型')
                    ->options(fn (?Order $record): array => $record ? self::TYPES : static::creatableTypes())
                    ->default(function (): ?string {
                        $type = request()->query('type');
                        $options = static::creatableTypes();

                        return is_string($type) && isset($options[$type]) ? $type : array_key_first($options);
                    })
                    ->disabled(fn (?Order $record): bool => $record !== null)
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('party_id', null))
                    ->required(),
                Select::make('party_id')
                    ->label(fn (Get $get, ?Order $record): string => ($record?->type ?? $get('type')) === 'purchase' ? '供應商' : '客戶')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search, Get $get, ?Order $record): array => static::parties($get('type'), $record)
                        ->where('is_active', true)
                        ->whereLike('name', "%{$search}%")
                        ->orderBy('name')
                        ->limit(30)
                        ->pluck('name', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn ($value, Get $get, ?Order $record): ?string => static::parties($get('type'), $record)
                        ->whereKey($value)->value('name'))
                    ->disabled(fn (?Order $record): bool => $record?->supplement_of_id !== null)
                    ->required(),
                DatePicker::make('order_date')->label('單據日期')->default(today())->required(),
            ]),
            Repeater::make('lines')
                ->label('品項')
                ->table([
                    TableColumn::make('品號與品名')->markAsRequired(),
                    TableColumn::make('訂購量')->markAsRequired()->width('9rem'),
                    TableColumn::make('未稅單價')->markAsRequired()->width('10rem'),
                ])
                ->schema([
                    WorkflowForm::product()->required(),
                    WorkflowForm::decimal('quantity', 0.001)->label('訂購量')->minValue(0.001)->required(),
                    WorkflowForm::decimal('unit_price', 0.0001)->label('未稅單價')
                        ->minValue(fn (?Order $record): float => $record?->supplement_kind === Order::PAID_SUPPLEMENT ? 0.0001 : 0)
                        ->disabled(fn (?Order $record): bool => $record?->supplement_kind === Order::GIFT_SUPPLEMENT)
                        ->required(fn (?Order $record): bool => $record?->supplement_kind !== Order::GIFT_SUPPLEMENT),
                ])
                ->addActionLabel('新增品項')
                ->reorderable(false)
                ->minItems(1)
                ->columnSpanFull(),
        ]);
    }

    private static function parties(mixed $type, ?Order $order): Builder
    {
        $type = $order?->type ?? $type;
        $query = $type === 'purchase' ? Supplier::query() : Customer::query();
        $allowed = $order ? static::canEdit($order) : is_string($type)
            && isset(self::TYPES[$type])
            && Gate::allows('create', [Order::class, $type]);

        return $allowed ? $query : $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label('單號')->searchable()->sortable(),
                TextColumn::make('type')->label('類型')->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
                TextColumn::make('party_name')->label('往來對象')->searchable()->sortable(),
                TextColumn::make('order_date')->label('單據日期')->date('Y-m-d')->sortable(),
                TextColumn::make('status')->label('狀態')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => static::statusColor($state)),
            ])
            ->defaultSort('order_date', 'desc')
            ->filters([
                SelectFilter::make('status')->label('狀態')->options(self::STATUS_LABELS),
                WorkflowForm::dateRange('order_date'),
                WorkflowForm::productFilter(),
            ])
            ->searchPlaceholder('搜尋單號或往來對象')
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('訂單資料')->columns(['sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                TextEntry::make('number')->label('單號'),
                TextEntry::make('type')->label('類型')->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
                TextEntry::make('status')->label('狀態')->badge()
                    ->formatStateUsing(fn (string $state, Order $record): string => $state === 'confirmed'
                        && $record->lines->contains(fn (OrderLine $line): bool => bccomp($line->processed_quantity, '0', 3) > 0)
                        ? '部分履約'
                        : self::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('party_name')->label('往來對象'),
                TextEntry::make('supplement_kind')->label('補單類型')
                    ->formatStateUsing(fn (string $state): string => self::SUPPLEMENT_LABELS[$state])
                    ->visible(fn (Order $record): bool => $record->supplement_kind !== null),
                TextEntry::make('supplementOf.number')->label('原採購單')
                    ->visible(fn (Order $record): bool => $record->supplement_of_id !== null)
                    ->url(fn (Order $record): ?string => $record->supplementOf && Gate::allows('view', $record->supplementOf)
                        ? static::getUrl('view', ['record' => $record->supplementOf])
                        : null),
                TextEntry::make('order_date')->label('單據日期')->date('Y-m-d'),
                TextEntry::make('total_amount')->label('未稅合計')->suffix(' 元')
                    ->visible(fn (Order $record): bool => Gate::allows('viewPrices', $record)),
                TextEntry::make('confirmed_at')->label('確認時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (Order $record): bool => $record->confirmed_at !== null),
                TextEntry::make('closed_at')->label('結清時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (Order $record): bool => $record->closed_at !== null),
                TextEntry::make('close_reason')->label('結清原因')
                    ->visible(fn (Order $record): bool => filled($record->close_reason)),
                TextEntry::make('voided_at')->label('作廢時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (Order $record): bool => $record->voided_at !== null),
                TextEntry::make('void_reason')->label('作廢原因')
                    ->visible(fn (Order $record): bool => filled($record->void_reason)),
            ]),
            RepeatableEntry::make('lines')
                ->label('品項與履約')
                ->columns(['sm' => 3, 'lg' => 5])
                ->schema(function (Order $record): array {
                    $purchase = $record->type === 'purchase';
                    $confirmed = $purchase ? $record->confirmedReceiptQuantities() : collect();

                    return [
                        TextEntry::make('product_sku')->label('品號'),
                        TextEntry::make('product_name')->label('品名'),
                        TextEntry::make('unit')->label('單位'),
                        TextEntry::make('quantity')->label('訂購量'),
                        TextEntry::make('processed_quantity')->label($purchase ? '已入庫量' : '已處理量'),
                        TextEntry::make('confirmed_receipt_quantity')->label('已收待驗量')->visible($purchase)
                            ->state(fn (OrderLine $record): string => $confirmed->get($record->id, '0.000')),
                        TextEntry::make('remaining_quantity')->label($purchase ? '尚未收到量' : '未交量')
                            ->state(fn (OrderLine $record): string => max('0.000', bcsub($record->remaining_quantity, $confirmed->get($record->id, '0.000'), 3))),
                        TextEntry::make('closed_quantity')->label('結清量')
                            ->visible($record->status === 'closed'),
                        TextEntry::make('unit_price')->label('未稅單價')
                            ->visible(Gate::allows('viewPrices', $record)),
                        TextEntry::make('amount')->label('未稅金額')->suffix(' 元')
                            ->visible(Gate::allows('viewPrices', $record)),
                    ];
                })
                ->columnSpanFull(),
            RepeatableEntry::make('supplements')
                ->label('相關補單')
                ->visible(fn (Order $record): bool => $record->type === 'purchase' && $record->supplements()->exists())
                ->columns(['sm' => 3])
                ->schema([
                    TextEntry::make('number')->label('單號')
                        ->url(fn (Order $record): ?string => Gate::allows('view', $record) ? static::getUrl('view', ['record' => $record]) : null),
                    TextEntry::make('supplement_kind')->label('補單類型')
                        ->formatStateUsing(fn (string $state): string => self::SUPPLEMENT_LABELS[$state]),
                    TextEntry::make('status')->label('狀態')
                        ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state]),
                ])
                ->columnSpanFull(),
            RepeatableEntry::make('inventoryDocuments')
                ->label('相關入庫與出貨單')
                ->state(fn (Order $record) => $record->inventoryDocuments()
                    ->whereIn('type', InventoryDocumentResource::viewableTypes())
                    ->latest('document_date')
                    ->get())
                ->columns(['sm' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('number')->label('單號')
                        ->url(fn (InventoryDocument $record): ?string => Gate::allows('view', $record)
                            ? InventoryDocumentResource::getUrl('view', ['record' => $record])
                            : null),
                    TextEntry::make('type')->label('類型')
                        ->formatStateUsing(fn (string $state): string => InventoryDocumentResource::TYPES[$state]),
                    TextEntry::make('status')->label('狀態')
                        ->formatStateUsing(fn (string $state): string => InventoryDocumentResource::STATUS_LABELS[$state]),
                    TextEntry::make('document_date')->label('單據日期')->date('Y-m-d'),
                ])
                ->placeholder('尚無相關單據')
                ->columnSpanFull(),
        ]);
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            'confirmed' => 'warning',
            'fulfilled', 'closed' => 'success',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
        ];
    }
}
