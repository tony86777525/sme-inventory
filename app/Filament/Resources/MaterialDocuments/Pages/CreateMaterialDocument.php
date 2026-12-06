<?php

namespace App\Filament\Resources\MaterialDocuments\Pages;

use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\MaterialDocument;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateMaterialDocument extends CreateRecord
{
    protected static string $resource = MaterialDocumentResource::class;

    public function mount(): void
    {
        parent::mount();
        $source = MaterialDocumentResource::findReturnSource(request()->query('return_of'));
        if ($source && request()->query('type') === 'return') {
            $this->form->fill(array_replace($this->data, ['type' => 'return', 'return_of_id' => $source->id, 'lines' => $source->returnableLines()]));

            return;
        }
        $order = MaterialDocumentResource::findOrder(request()->query('manufacturing_order'));
        if ($order && ($this->data['type'] ?? null) === 'issue') {
            $this->form->fill(array_replace($this->data, ['manufacturing_order_id' => $order->id, 'lines' => $order->remainingLines()]));
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        return WorkflowForm::save(fn (): MaterialDocument => app(ManufacturingWorkflow::class)->saveMaterialDocument(
            auth()->user(), $data['type'], $data['document_date'], $data['lines'],
            order: $data['type'] === 'issue' ? MaterialDocumentResource::requireOrder($data['manufacturing_order_id'] ?? null) : null,
            returnOf: $data['type'] === 'return' ? MaterialDocumentResource::requireReturnSource($data['return_of_id'] ?? null) : null,
            reason: $data['reason'] ?? null,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return MaterialDocumentResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
