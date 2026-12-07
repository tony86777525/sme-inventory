<?php

namespace App\Filament\Resources\MaterialDocuments;

use App\Filament\Resources\ManufacturingOrders\ManufacturingOrderResource;
use App\Filament\Resources\MaterialDocuments\Pages\CreateMaterialDocument;
use App\Filament\Resources\MaterialDocuments\Pages\EditMaterialDocument;
use App\Filament\Resources\MaterialDocuments\Pages\ListMaterialDocuments;
use App\Filament\Resources\MaterialDocuments\Pages\ViewMaterialDocument;
use App\Filament\Resources\WorkflowForm;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Models\Warehouse;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class MaterialDocumentResource extends Resource
{
    protected static ?string $model = MaterialDocument::class;

    protected static ?string $modelLabel = '領退料單';

    protected static ?string $pluralModelLabel = '領退料單';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|UnitEnum|null $navigationGroup = '領退料';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 30;

    public const TYPES = ['issue' => '領料單', 'return' => '退料單'];

    public const STATUS_LABELS = ['draft' => '草稿', 'submitted' => '待確認', 'posted' => '已完成', 'returned' => '已退回修改', 'void' => '已取消', 'reversed' => '已沖銷'];

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return auth()->user()->hasRole('manager', 'warehouse') ? $query : $query->where('created_by', auth()->id());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('申請資料')->columns(3)->columnSpanFull()->schema([
                Select::make('type')->label('類型')->options(self::TYPES)->required()
                    ->default(fn (): string => request()->query('type') === 'return' ? 'return' : 'issue')
                    ->disabled(fn (?MaterialDocument $record): bool => $record !== null)->dehydrated()->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('manufacturing_order_id', null);
                        $set('return_of_id', null);
                        $set('lines', []);
                    }),
                DatePicker::make('document_date')->label('單據日期')->required()->default(today()),
                Select::make('manufacturing_order_id')->label('來源製令')->placeholder('不指定製令，一般領料')
                    ->visible(fn (Get $get): bool => $get('type') !== 'return')->searchable()->preload()->dynamicOptions(false)
                    ->options(fn (): array => self::sourceOrderOptions())->getSearchResultsUsing(fn (string $search): array => self::sourceOrderOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::findOrder($value)?->number)->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('lines', self::findOrder($state)?->remainingLines() ?? [])),
                Select::make('return_of_id')->label('原領料單')->required(fn (Get $get): bool => $get('type') === 'return')
                    ->visible(fn (Get $get): bool => $get('type') === 'return')->searchable()->preload()->dynamicOptions(false)
                    ->options(fn (): array => self::sourceIssueOptions())->getSearchResultsUsing(fn (string $search): array => self::sourceIssueOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::findReturnSource($value)?->number)->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('lines', self::findReturnSource($state)?->returnableLines() ?? [])),
                Textarea::make('reason')->label('備註')->maxLength(1000)->columnSpanFull(),
            ]),
            Repeater::make('lines')->label('申請明細')
                ->helperText(fn (Get $get): string => $get('type') === 'return'
                    ? '退料依原發料明細辦理，回補原發料倉庫。請留下本次退回的明細並填寫數量。'
                    : '製令供帶入與用量比較，可增加其他子件及數量。跨倉領料可將同一子件拆成多筆。')
                ->table(fn (Get $get): array => $get('type') === 'return'
                    ? [TableColumn::make('原發料品項與倉庫'), TableColumn::make('退料數量')->width('11rem')]
                    : [TableColumn::make('子件品號與品名'), TableColumn::make('領料數量')->width('10rem'), TableColumn::make('取料倉庫')->width('14rem')])
                ->schema(fn (Get $get): array => $get('type') === 'return' ? [
                    Select::make('issue_line_id')->label('原發料品項與倉庫')->required()->searchable()->preload()
                        ->options(fn (Get $get): array => self::returnLineOptions($get('../../return_of_id'))),
                    WorkflowForm::decimal('quantity', 0.001)->label('退料數量')->required()->minValue(0.001),
                ] : [
                    WorkflowForm::product()->required(),
                    WorkflowForm::decimal('quantity', 0.001)->label('領料數量')->required()->minValue(0.001),
                    Select::make('warehouse_id')->label('取料倉庫')->required()->searchable()->options(fn (): array => Warehouse::options()),
                ])->reorderable(false)->minItems(1)->defaultItems(0)->addActionLabel('新增明細')->columnSpanFull(),
        ]);
    }

    public static function findOrder(mixed $id): ?ManufacturingOrder
    {
        if (! $id) {
            return null;
        }
        $order = ManufacturingOrder::query()->where('status', 'confirmed')->find($id);

        return $order && Gate::allows('view', $order) ? $order : null;
    }

    public static function findReturnSource(mixed $id): ?MaterialDocument
    {
        if (! $id) {
            return null;
        }

        return self::getEloquentQuery()->where('type', 'issue')->where('status', 'posted')->find($id);
    }

    public static function requireOrder(mixed $id): ?ManufacturingOrder
    {
        $order = self::findOrder($id);
        if ($id && ! $order) {
            throw ValidationException::withMessages(['manufacturing_order_id' => '來源製令已不可使用，請重新選擇或改為一般領料。']);
        }

        return $order;
    }

    public static function requireReturnSource(mixed $id): MaterialDocument
    {
        $source = self::findReturnSource($id);
        if (! $source) {
            throw ValidationException::withMessages(['return_of_id' => '請選擇可查看且已完成發料的原領料單。']);
        }

        return $source;
    }

    public static function sourceOrderOptions(?string $search = null): array
    {
        return ManufacturingOrderResource::getEloquentQuery()->where('status', 'confirmed')
            ->when(filled($search), fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereLike('number', "%{$search}%")->orWhereLike('production_name', "%{$search}%")))
            ->orderBy('document_date', 'desc')->orderBy('id', 'desc')->limit(30)->get()
            ->mapWithKeys(fn (ManufacturingOrder $order): array => [$order->id => $order->number.' '.$order->production_name])->all();
    }

    public static function sourceIssueOptions(?string $search = null): array
    {
        return self::getEloquentQuery()->where('type', 'issue')->where('status', 'posted')
            ->when(filled($search), fn (Builder $query) => $query->whereLike('number', "%{$search}%"))
            ->orderBy('document_date', 'desc')->orderBy('id', 'desc')->limit(30)->pluck('number', 'id')->all();
    }

    public static function returnLineOptions(mixed $returnOfId): array
    {
        $source = self::findReturnSource($returnOfId);
        if (! $source) {
            return [];
        }
        $available = collect($source->returnableLines())->keyBy('issue_line_id');

        return $source->lines()->with('warehouse')->get()->mapWithKeys(function ($line) use ($available): array {
            $quantity = $available->get($line->id)['quantity'] ?? '0.000';

            return [$line->id => $line->product_sku.' '.$line->product_name.' / '.$line->warehouse->name.' / 可退 '.$quantity.' '.$line->unit];
        })->all();
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('number')->label('單號')->searchable()->sortable(),
            TextColumn::make('type')->label('類型')->badge()->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
            TextColumn::make('document_date')->label('日期')->date('Y-m-d')->sortable(),
            TextColumn::make('manufacturingOrder.number')->label('來源製令')->placeholder('一般領料'),
            TextColumn::make('creator.name')->label('申請人'),
            TextColumn::make('status')->label('狀態')->badge()->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state])
                ->color(fn (string $state): string => match ($state) {
                    'posted' => 'success', 'returned' => 'warning', 'reversed' => 'danger', default => 'gray'
                }),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('type')->label('類型')->options(self::TYPES),
            SelectFilter::make('status')->label('狀態')->options(self::STATUS_LABELS),
            WorkflowForm::dateRange('document_date'),
        ])->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('申請資料')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('number')->label('單號'),
                TextEntry::make('type')->label('類型')->formatStateUsing(fn (string $state): string => self::TYPES[$state]),
                TextEntry::make('status')->label('狀態')->badge()->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state]),
                TextEntry::make('document_date')->label('日期')->date('Y-m-d'), TextEntry::make('creator.name')->label('申請人'),
                TextEntry::make('manufacturingOrder.number')->label('來源製令')->placeholder('一般領料')
                    ->url(fn (MaterialDocument $record): ?string => $record->manufacturing_order_id ? ManufacturingOrderResource::getUrl('view', ['record' => $record->manufacturing_order_id]) : null),
                TextEntry::make('returnOf.number')->label('原領料單')->visible(fn (MaterialDocument $record): bool => $record->type === 'return')
                    ->url(fn (MaterialDocument $record): ?string => $record->return_of_id ? self::getUrl('view', ['record' => $record->return_of_id]) : null),
                TextEntry::make('reason')->label('備註')->visible(fn (MaterialDocument $record): bool => filled($record->reason)),
                TextEntry::make('returned_reason')->label('退回修改原因')->visible(fn (MaterialDocument $record): bool => filled($record->returned_reason)),
                TextEntry::make('posted_at')->label('倉管確認時間')->dateTime('Y-m-d H:i')->visible(fn (MaterialDocument $record): bool => $record->posted_at !== null),
                TextEntry::make('reversed_at')->label('沖銷時間')->dateTime('Y-m-d H:i')->visible(fn (MaterialDocument $record): bool => $record->reversed_at !== null),
                TextEntry::make('reversedBy.name')->label('沖銷人員')->visible(fn (MaterialDocument $record): bool => $record->reversed_at !== null),
                TextEntry::make('reversal_reason')->label('沖銷原因')->visible(fn (MaterialDocument $record): bool => $record->reversed_at !== null),
            ]),
            RepeatableEntry::make('lines')->label('明細')
                ->table([EntryColumn::make('品號'), EntryColumn::make('品名'), EntryColumn::make('數量'), EntryColumn::make('單位'), EntryColumn::make('倉庫')])
                ->schema([TextEntry::make('product_sku'), TextEntry::make('product_name'), TextEntry::make('quantity'), TextEntry::make('unit'), TextEntry::make('warehouse.name')])->columnSpanFull(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListMaterialDocuments::route('/'), 'create' => CreateMaterialDocument::route('/create'),
            'view' => ViewMaterialDocument::route('/{record}'), 'edit' => EditMaterialDocument::route('/{record}/edit')];
    }
}
