<?php

namespace App\Filament\Resources\InventoryDocuments\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInventoryDocuments extends ListRecords
{
    protected static string $resource = InventoryDocumentResource::class;

    protected function getHeaderActions(): array
    {
        $types = InventoryDocumentResource::creatableTypes();

        return [
            CreateAction::make()->label('建立庫存單據')->visible(isset($types['receipt'])),
            Action::make('createOpening')->label('建立期初開帳')->visible(isset($types['opening']))
                ->url(InventoryDocumentResource::getUrl('create', ['type' => 'opening'])),
            Action::make('createAdjustment')->label('建立庫存調整')->visible(isset($types['adjustment']))
                ->url(InventoryDocumentResource::getUrl('create', ['type' => 'adjustment'])),
        ];
    }
}
