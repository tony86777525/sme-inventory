<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\Order;
use App\Services\OrderWorkflow;
use Filament\Resources\Pages\CreateRecord;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    protected function handleRecordCreation(array $data): Order
    {
        return WorkflowForm::save(fn (): Order => app(OrderWorkflow::class)->saveDraft(
            auth()->user(),
            $data['type'],
            (int) $data['party_id'],
            $data['order_date'],
            $data['lines'],
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return OrderResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
