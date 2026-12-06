<?php

namespace App\Filament\Resources\ReceiptAcceptances;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\Pages\ListReceiptAcceptances;
use App\Filament\Resources\ReceiptAcceptances\Pages\ReviewReceiptAcceptance;
use App\Filament\Resources\ReceiptAcceptances\Pages\ViewReceiptAcceptance;
use App\Models\ReceiptAcceptance;
use App\Models\ReceiptAcceptanceLine;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as InfolistTableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

class ReceiptAcceptanceResource extends Resource
{
    protected static ?string $model = ReceiptAcceptance::class;

    protected static ?string $modelLabel = '驗收單';

    protected static ?string $pluralModelLabel = '驗收單';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|UnitEnum|null $navigationGroup = '採購';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    public const HANDLING_LABELS = [
        'normal' => '正常收料',
        'gift' => '贈品',
        'increase' => '調整採購單數量',
        'defer' => '另補單',
        'supplement' => '補單驗收',
        'return' => '退料',
    ];

    public static function status(ReceiptAcceptance $record): string
    {
        if ($record->accepted_at === null) {
            return '舊制未完成';
        }

        return $record->reversed_at !== null ? '已沖銷' : ($record->lines()->posting()->exists() ? '已驗收入庫' : '已處理');
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('order'))
            ->columns([
                TextColumn::make('number')->label('驗收單號')->searchable(),
                TextColumn::make('order.number')->label('採購單號')->searchable(),
                TextColumn::make('status')->label('狀態')->state(fn (ReceiptAcceptance $record): string => self::status($record)),
                TextColumn::make('accepted_at')->label('完成時間')->dateTime('Y-m-d H:i'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('來源單據')->columns(['sm' => 2, 'lg' => 4])->columnSpanFull()->schema([
                TextEntry::make('number')->label('驗收單號'),
                TextEntry::make('order.number')->label('採購單號')
                    ->url(fn (ReceiptAcceptance $record): ?string => $record->order && Gate::allows('view', $record->order)
                        ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                TextEntry::make('status')->label('狀態')->state(fn (ReceiptAcceptance $record): string => self::status($record)),
                TextEntry::make('accepted_at')->label('完成時間')->dateTime('Y-m-d H:i'),
            ]),
            RepeatableEntry::make('lines')->label('驗收明細')
                ->table(fn (ReceiptAcceptance $record): array => array_values(array_filter([
                    InfolistTableColumn::make('來源收料單'),
                    InfolistTableColumn::make('品號與品名'),
                    InfolistTableColumn::make('數量')->alignEnd(),
                    InfolistTableColumn::make('處理方式'),
                    InfolistTableColumn::make('處理結果'),
                    InfolistTableColumn::make('入庫倉庫'),
                    self::hasSupplementLinks($record) ? InfolistTableColumn::make('關聯單據') : null,
                    InfolistTableColumn::make('單價')->alignEnd(),
                    InfolistTableColumn::make('未稅金額')->alignEnd(),
                ])))->columnSpanFull()->schema(fn (ReceiptAcceptance $record): array => array_values(array_filter([
                    TextEntry::make('receiptLine.document.number')->label('來源收料單')
                        ->url(fn (ReceiptAcceptanceLine $record): string => InventoryDocumentResource::getUrl('view', ['record' => $record->receiptLine->inventory_document_id])),
                    TextEntry::make('product')->label('品號與品名')
                        ->state(fn (ReceiptAcceptanceLine $record): string => $record->receiptLine->product_sku.' '.$record->receiptLine->product_name),
                    TextEntry::make('quantity')->label('數量')->alignEnd()
                        ->suffix(fn (ReceiptAcceptanceLine $record): string => ' '.$record->receiptLine->unit),
                    TextEntry::make('handling')->label('處理方式')
                        ->formatStateUsing(fn (string $state): string => self::HANDLING_LABELS[$state]),
                    TextEntry::make('result')->label('處理結果')
                        ->state(fn (ReceiptAcceptanceLine $record): string => $record->handling === 'defer' || $record->acceptance->reversed_at === null ? '已處理' : '已沖銷'),
                    TextEntry::make('warehouse.name')->label('入庫倉庫')->placeholder('不入庫'),
                    self::hasSupplementLinks($record) ? TextEntry::make('supplement_documents')->label('關聯單據')->placeholder('—')
                        ->state(fn (ReceiptAcceptanceLine $record): ?HtmlString => self::supplementLinks($record)) : null,
                    TextEntry::make('unit_price')->label('單價')->alignEnd(),
                    TextEntry::make('amount')->label('未稅金額')->suffix(' 元')->alignEnd(),
                ]))),
        ]);
    }

    private static function hasSupplementLinks(ReceiptAcceptance $record): bool
    {
        return $record->lines->contains(fn (ReceiptAcceptanceLine $line): bool => $line->supplement_order_id !== null);
    }

    private static function supplementLinks(ReceiptAcceptanceLine $record): ?HtmlString
    {
        $links = [];
        if ($order = $record->supplementOrder) {
            $label = e($order->number);
            $links[] = Gate::allows('view', $order)
                ? '<a class="fi-link fi-color-primary" href="'.e(OrderResource::getUrl('view', ['record' => $order])).'">'.$label.'</a>'
                : $label;
        }
        if ($acceptance = $record->supplementAcceptance) {
            $label = e($acceptance->number);
            $links[] = Gate::allows('view', $acceptance)
                ? '<a class="fi-link fi-color-primary" href="'.e(self::getUrl('view', ['record' => $acceptance])).'">'.$label.'</a>'
                : $label;
        }

        return $links === [] ? null : new HtmlString(implode('<br>', $links));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceiptAcceptances::route('/'),
            'review' => ReviewReceiptAcceptance::route('/review/{order}'),
            'view' => ViewReceiptAcceptance::route('/{record}'),
        ];
    }
}
