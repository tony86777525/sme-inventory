<?php

namespace App\Filament\Resources\ProductionProducts\Pages;

use App\Filament\Resources\ProductionProducts\ProductionProductResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ProductionProduct;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateProductionProduct extends CreateRecord
{
    protected static string $resource = ProductionProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return WorkflowForm::save(fn (): ProductionProduct => app(ManufacturingWorkflow::class)->saveProductionProduct(
            auth()->user(), $data, $data['lines'],
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return ProductionProductResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
