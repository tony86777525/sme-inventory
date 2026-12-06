<?php

namespace App\Filament\Resources\ProductionProducts\Pages;

use App\Filament\Resources\ProductionProducts\ProductionProductResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewProductionProduct extends ViewRecord
{
    protected static string $resource = ProductionProductResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}
