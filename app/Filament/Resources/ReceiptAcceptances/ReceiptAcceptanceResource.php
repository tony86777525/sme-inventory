<?php

namespace App\Filament\Resources\ReceiptAcceptances;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\Pages\ListReceiptAcceptances;
use App\Filament\Resources\ReceiptAcceptances\Pages\ReviewReceiptAcceptance;
use App\Filament\Resources\ReceiptAcceptances\Pages\ViewReceiptAcceptance;
use App\Models\InventoryDocument;
use App\Models\ReceiptAcceptance;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class ReceiptAcceptanceResource extends Resource
{
    protected static ?string $model = ReceiptAcceptance::class;

    protected static ?string $modelLabel = '驗收單';

    protected static ?string $pluralModelLabel = '驗收單';

    protected static ?string $recordTitleAttribute = 'number';

    protected static string|UnitEnum|null $navigationGroup = '採購';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    public static function status(ReceiptAcceptance $record): string
    {
        return match (true) {
            $record->reversed_at !== null || $record->receipt?->status === 'reversed' => '入庫已沖銷',
            $record->accepted_at !== null => '已驗收入庫',
            default => '舊制未完成',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with(['order', 'receipt']))
            ->columns([
                TextColumn::make('number')->label('驗收單號')->searchable(),
                TextColumn::make('order.number')->label('採購單號')->searchable(),
                TextColumn::make('status')->label('狀態')->state(fn (ReceiptAcceptance $record): string => self::status($record)),
                TextColumn::make('accepted_at')->label('入庫時間')->dateTime('Y-m-d H:i'),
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
                TextEntry::make('accepted_at')->label('入庫時間')->dateTime('Y-m-d H:i'),
            ]),
            RepeatableEntry::make('batches')->label('收料批次與倉別')
                ->state(fn (ReceiptAcceptance $record): array => $record->comparison['receipts'] ?? $record->sourceReceipts()
                    ->map(fn (InventoryDocument $receipt): array => [
                        'number' => $receipt->number,
                        'warehouse' => $receipt->warehouse->name,
                    ])->all())
                ->columns(2)->columnSpanFull()->schema([
                    TextEntry::make('number')->label('收料單號'),
                    TextEntry::make('warehouse')->label('入庫倉'),
                ]),
            RepeatableEntry::make('comparison')->label('驗收時的數量比對')
                ->state(fn (ReceiptAcceptance $record): array => $record->comparison['items'] ?? $record->comparison ?? [])
                ->columns(['sm' => 3, 'lg' => 6])->columnSpanFull()->schema([
                    TextEntry::make('product')->label('品號與品名'),
                    TextEntry::make('unit')->label('單位'),
                    TextEntry::make('ordered')->label('訂購量'),
                    TextEntry::make('processed')->label('先前已入庫量'),
                    TextEntry::make('received')->label('本次驗收量'),
                    TextEntry::make('outstanding')->label('尚未收到量')
                        ->visible(fn (ReceiptAcceptance $record): bool => $record->receipt_id === null),
                    TextEntry::make('remaining')->label('入庫前未交量')
                        ->visible(fn (ReceiptAcceptance $record): bool => $record->receipt_id !== null),
                ]),
        ]);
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
