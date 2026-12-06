<?php

namespace App\Filament\Resources\ProductionProducts\Pages;

use App\Filament\Resources\ProductionProducts\ProductionProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProductionProducts extends ListRecords
{
    protected static string $resource = ProductionProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
