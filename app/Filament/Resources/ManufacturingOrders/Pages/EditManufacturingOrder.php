<?php

namespace App\Filament\Resources\ManufacturingOrders\Pages;

use App\Filament\Resources\ManufacturingOrders\ManufacturingOrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ManufacturingOrder;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditManufacturingOrder extends EditRecord
{
    protected static string $resource = ManufacturingOrderResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->getRecord()->lines->map(fn ($line): array => $line->only(['product_id', 'quantity']))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return WorkflowForm::save(fn (): ManufacturingOrder => app(ManufacturingWorkflow::class)->saveManufacturingOrder(
            auth()->user(), (int) $data['production_product_id'], $data['document_date'], $data['quantity'], $record, $data['lines'],
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return ManufacturingOrderResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
