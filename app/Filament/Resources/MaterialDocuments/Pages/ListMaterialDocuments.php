<?php

namespace App\Filament\Resources\MaterialDocuments\Pages;

use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Models\MaterialDocument;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListMaterialDocuments extends ListRecords
{
    protected static string $resource = MaterialDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createIssue')->label('建立領料單')->visible(Gate::allows('create', [MaterialDocument::class, 'issue']))
                ->url(MaterialDocumentResource::getUrl('create', ['type' => 'issue'])),
            Action::make('createReturn')->label('建立退料單')->color('gray')->visible(Gate::allows('create', [MaterialDocument::class, 'return']))
                ->url(MaterialDocumentResource::getUrl('create', ['type' => 'return'])),
        ];
    }
}
