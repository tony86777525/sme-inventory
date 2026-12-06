<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    public function getTabs(): array
    {
        $tabs = [];

        foreach (OrderResource::viewableTypes() as $type) {
            $tabs[$type] = Tab::make(OrderResource::TYPES[$type])
                ->modifyQueryUsing(fn (Builder $query) => $query->where('type', $type));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('建立採購單')
                ->url(fn (): string => OrderResource::getUrl('create', ['type' => $this->activeTab])),
        ];
    }
}
