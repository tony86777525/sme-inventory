<?php

namespace App\Filament\Resources\ReceiptAcceptances;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\Pages\ListReceiptAcceptances;
use App\Filament\Resources\ReceiptAcceptances\Pages\ViewReceiptAcceptance;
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
            $record->receipt->status === 'reversed' => '入庫已沖銷',
            $record->accepted_at !== null => '已驗收入庫',
            $record->receipt->status === 'void' => '收料單已作廢',
            $record->receipt->order->status !== 'confirmed' => '來源訂單已停止履約',
            $record->receipt->readyToPost() => '待驗收',
            default => '待倉管確認',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('receipt.order'))
            ->columns([
                TextColumn::make('number')->label('驗收單號')->searchable(),
                TextColumn::make('receipt.number')->label('收料單號')->searchable(),
                TextColumn::make('receipt.order.number')->label('採購單號')->searchable(),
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
                TextEntry::make('receipt.number')->label('收料單號')
                    ->url(fn (ReceiptAcceptance $record): ?string => Gate::allows('view', $record->receipt)
                        ? InventoryDocumentResource::getUrl('view', ['record' => $record->receipt]) : null),
                TextEntry::make('receipt.order.number')->label('採購單號')
                    ->url(fn (ReceiptAcceptance $record): ?string => Gate::allows('view', $record->receipt->order)
                        ? OrderResource::getUrl('view', ['record' => $record->receipt->order]) : null),
                TextEntry::make('status')->label('狀態')->state(fn (ReceiptAcceptance $record): string => self::status($record)),
                TextEntry::make('accepted_at')->label('入庫時間')->dateTime('Y-m-d H:i')
                    ->visible(fn (ReceiptAcceptance $record): bool => $record->accepted_at !== null),
            ]),
            RepeatableEntry::make('comparison')->label('數量比對')
                ->state(fn (ReceiptAcceptance $record): array => $record->comparison ?? $record->currentComparison())
                ->columns(['sm' => 3, 'lg' => 6])->columnSpanFull()->schema([
                    TextEntry::make('product')->label('品號與品名'),
                    TextEntry::make('unit')->label('單位'),
                    TextEntry::make('ordered')->label('採購量'),
                    TextEntry::make('processed')->label('已入庫量'),
                    TextEntry::make('remaining')->label('入庫前未交量'),
                    TextEntry::make('received')->label('本次實收量'),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceiptAcceptances::route('/'),
            'view' => ViewReceiptAcceptance::route('/{record}'),
        ];
    }
}
