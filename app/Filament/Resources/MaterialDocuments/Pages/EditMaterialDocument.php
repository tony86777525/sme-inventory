<?php

namespace App\Filament\Resources\MaterialDocuments\Pages;

use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\MaterialDocument;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditMaterialDocument extends EditRecord
{
    protected static string $resource = MaterialDocumentResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        $data['lines'] = $record->lines->map(fn ($line): array => $line->only($record->type === 'return' ? ['issue_line_id', 'quantity'] : ['product_id', 'warehouse_id', 'quantity']))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return WorkflowForm::save(fn (): MaterialDocument => app(ManufacturingWorkflow::class)->saveMaterialDocument(
            auth()->user(), $record->type, $data['document_date'], $data['lines'],
            order: $record->type === 'issue' ? MaterialDocumentResource::requireOrder($data['manufacturing_order_id'] ?? null) : null,
            returnOf: $record->type === 'return' ? MaterialDocumentResource::requireReturnSource($data['return_of_id'] ?? null) : null,
            record: $record, reason: $data['reason'] ?? null,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return MaterialDocumentResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
