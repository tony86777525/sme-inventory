<?php

namespace App\Filament\Resources\ManufacturingOrders\Pages;

use App\Filament\Resources\ManufacturingOrders\ManufacturingOrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ManufacturingOrder;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateManufacturingOrder extends CreateRecord
{
    protected static string $resource = ManufacturingOrderResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return WorkflowForm::save(fn (): ManufacturingOrder => app(ManufacturingWorkflow::class)->saveManufacturingOrder(
            auth()->user(), (int) $data['production_product_id'], $data['document_date'], $data['quantity'], lines: $data['lines'],
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return ManufacturingOrderResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
