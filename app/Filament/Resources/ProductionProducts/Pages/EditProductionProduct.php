<?php

namespace App\Filament\Resources\ProductionProducts\Pages;

use App\Filament\Resources\ProductionProducts\ProductionProductResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ProductionProduct;
use App\Services\ManufacturingWorkflow;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditProductionProduct extends EditRecord
{
    protected static string $resource = ProductionProductResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->getRecord()->recipeLines->map(fn ($line): array => $line->only(['product_id', 'quantity']))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return WorkflowForm::save(fn (): ProductionProduct => app(ManufacturingWorkflow::class)->saveProductionProduct(
            auth()->user(), $data, $data['lines'], $record,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return ProductionProductResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
