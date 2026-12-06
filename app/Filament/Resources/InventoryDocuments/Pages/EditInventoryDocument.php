<?php

namespace App\Filament\Resources\InventoryDocuments\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Services\InventoryWorkflow;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInventoryDocument extends EditRecord
{
    protected static string $resource = InventoryDocumentResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var InventoryDocument $document */
        $document = $this->getRecord();

        $sourceKey = InventoryDocumentResource::usesOrder($document->type) ? 'order_line_id' : 'product_id';

        $data['lines'] = $document->lines->map(fn (InventoryDocumentLine $line): array => $line->only(
            $document->type === 'receipt' ? [$sourceKey, 'quantity', 'suggested_handling'] : [$sourceKey, 'quantity'],
        ))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): InventoryDocument
    {
        return WorkflowForm::save(fn (): InventoryDocument => app(InventoryWorkflow::class)->saveDraft(
            auth()->user(),
            $record->type,
            $data['document_date'],
            $data['lines'],
            $record->order,
            $data['reason'] ?? null,
            $record,
            warehouseId: isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return InventoryDocumentResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
