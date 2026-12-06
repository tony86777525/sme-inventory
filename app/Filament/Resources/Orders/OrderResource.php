<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ReceiptAcceptance;
use App\Models\Supplier;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as InfolistTableColumn;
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
    ];

    public const STATUS_LABELS = [
        'draft' => '草稿',
        'confirmed' => '待履約',
        'fulfilled' => '已履約',
        'closed' => '已結清',
        'void' => '已作廢',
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
                ->group('採購')
                ->icon('heroicon-o-shopping-cart')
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
                    ->label('供應商')
                    ->searchable()
                    ->preload()
                    ->dynamicOptions(false)
                    ->options(fn (Get $get, ?Order $record): array => static::partyOptions($get('type'), $record))
                    ->getSearchResultsUsing(fn (string $search, Get $get, ?Order $record): array => static::partyOptions($get('type'), $record, $search))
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
                        ->minValue(0)->required(),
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
        $query = Supplier::query();
        $allowed = $order ? static::canEdit($order) : is_string($type)
            && isset(self::TYPES[$type])
            && Gate::allows('create', [Order::class, $type]);

        return $allowed ? $query : $query->whereRaw('1 = 0');
    }

    private static function partyOptions(mixed $type, ?Order $order, ?string $search = null): array
    {
        return static::parties($type, $order)
            ->where('is_active', true)
            ->when(filled($search), fn (Builder $query) => $query->whereLike('name', "%{$search}%"))
            ->orderBy('name')
            ->limit(30)
            ->pluck('name', 'id')
            ->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('supplementOf'))
            ->columns([
                TextColumn::make('number')->label('單號')->searchable()->sortable()
                    ->description(fn (Order $record): ?string => $record->supplementOf ? '原採購單：'.$record->supplementOf->number : null),
                TextColumn::make('type')->label('類型')->badge()
                    ->formatStateUsing(fn (string $state, Order $record): string => $record->supplement_of_id !== null ? '採購單（另補單）' : self::TYPES[$state])
                    ->color(fn (Order $record): string => $record->supplement_of_id !== null ? 'warning' : 'gray'),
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
                TextEntry::make('type')->label('類型')->badge()
                    ->formatStateUsing(fn (string $state, Order $record): string => $record->supplement_of_id !== null ? '採購單（另補單）' : self::TYPES[$state])
                    ->color(fn (Order $record): string => $record->supplement_of_id !== null ? 'warning' : 'gray'),
                TextEntry::make('status')->label('狀態')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('party_name')->label('往來對象'),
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
                ->table(fn (Order $record): array => array_values(array_filter([
                    InfolistTableColumn::make('品號'),
                    InfolistTableColumn::make('品名'),
                    InfolistTableColumn::make('訂購量')->alignEnd(),
                    InfolistTableColumn::make('採購履約量')->alignEnd(),
                    Gate::allows('viewPrices', $record) ? InfolistTableColumn::make('未稅單價')->alignEnd() : null,
                    Gate::allows('viewPrices', $record) ? InfolistTableColumn::make('未稅金額')->alignEnd() : null,
                ])))
                ->schema(fn (Order $record): array => [
                    TextEntry::make('product_sku')->label('品號'),
                    TextEntry::make('product_name')->label('品名'),
                    TextEntry::make('quantity')->label('訂購量')->alignEnd()
                        ->suffix(fn (OrderLine $record): string => ' '.$record->unit),
                    TextEntry::make('processed_quantity')->label('履約量')->alignEnd()
                        ->suffix(fn (OrderLine $record): string => ' '.$record->unit),
                    TextEntry::make('unit_price')->label('未稅單價')->alignEnd()
                        ->visible(Gate::allows('viewPrices', $record)),
                    TextEntry::make('amount')->label('未稅金額')->suffix(' 元')->alignEnd()
                        ->visible(Gate::allows('viewPrices', $record)),
                ])
                ->columnSpanFull(),
            RepeatableEntry::make('giftLines')
                ->label('贈品入庫')
                ->visible(fn (Order $record): bool => $record->type === 'purchase')
                ->state(fn (Order $record) => $record->lines
                    ->filter(fn (OrderLine $line): bool => bccomp($line->gift_quantity, '0', 3) > 0))
                ->table([
                    InfolistTableColumn::make('品號'),
                    InfolistTableColumn::make('品名'),
                    InfolistTableColumn::make('贈品入庫量')->alignEnd(),
                ])
                ->schema([
                    TextEntry::make('product_sku')->label('品號'),
                    TextEntry::make('product_name')->label('品名'),
                    TextEntry::make('gift_quantity')->label('贈品入庫量')->alignEnd()
                        ->suffix(fn (OrderLine $record): string => ' '.$record->unit),
                ])
                ->placeholder('尚無贈品入庫')
                ->columnSpanFull(),
            RepeatableEntry::make('supplements')
                ->label('相關補單')
                ->visible(fn (Order $record): bool => $record->type === 'purchase' && $record->supplements()->exists())
                ->columns(['sm' => 3])
                ->schema([
                    TextEntry::make('number')->label('單號')
                        ->url(fn (Order $record): ?string => Gate::allows('view', $record) ? static::getUrl('view', ['record' => $record]) : null),
                    TextEntry::make('status')->label('狀態')
                        ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state]),
                ])
                ->columnSpanFull(),
            RepeatableEntry::make('orderAcceptances')
                ->label('相關驗收單')
                ->table([
                    InfolistTableColumn::make('驗收單號'),
                    InfolistTableColumn::make('完成時間'),
                    InfolistTableColumn::make('狀態'),
                ])
                ->visible(fn (Order $record): bool => $record->type === 'purchase' && Gate::allows('viewAny', ReceiptAcceptance::class))
                ->state(fn (Order $record) => ReceiptAcceptance::query()->where('order_id', $record->id)->latest('id')->get())
                ->schema([
                    TextEntry::make('number')->label('驗收單號')
                        ->url(fn (ReceiptAcceptance $record): string => ReceiptAcceptanceResource::getUrl('view', ['record' => $record])),
                    TextEntry::make('accepted_at')->label('完成時間')->dateTime('Y-m-d H:i'),
                    TextEntry::make('status')->label('狀態')->state(fn (ReceiptAcceptance $record): string => ReceiptAcceptanceResource::status($record)),
                ])->columnSpanFull(),
            RepeatableEntry::make('inventoryDocuments')
                ->label('相關收料單')
                ->state(fn (Order $record) => $record->inventoryDocuments()
                    ->whereIn('type', InventoryDocumentResource::viewableTypes())
                    ->latest('document_date')
                    ->get())
                ->table([
                    InfolistTableColumn::make('單號'),
                    InfolistTableColumn::make('類型'),
                    InfolistTableColumn::make('狀態'),
                    InfolistTableColumn::make('單據日期'),
                ])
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
