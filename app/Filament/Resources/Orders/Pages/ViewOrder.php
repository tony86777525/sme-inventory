<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('編輯草稿'),
            Action::make('createInventoryDocument')
                ->label('建立收料單')
                ->visible(fn (Order $record): bool => $record->supplement_of_id === null && $record->status === 'confirmed')
                ->authorize(fn (Order $record): bool => Gate::allows('create', [
                    InventoryDocument::class, 'receipt',
                ]))
                ->url(fn (Order $record): string => InventoryDocumentResource::getUrl('create', [
                    'type' => 'receipt',
                    'order' => $record->getKey(),
                ])),
            Action::make('reviewAcceptance')
                ->label('新增驗收單')
                ->visible(fn (Order $record): bool => $record->type === 'purchase' && Gate::allows('create', ReceiptAcceptance::class)
                    && InventoryDocumentLine::query()->eligibleForAcceptance($record)->exists())
                ->url(fn (Order $record): string => ReceiptAcceptanceResource::getUrl('review', ['order' => $record])),
        ];
    }
}
