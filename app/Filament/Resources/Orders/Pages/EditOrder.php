<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\Order;
use App\Models\OrderLine;
use App\Services\OrderWorkflow;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Order $order */
        $order = $this->getRecord();

        $data['party_id'] = $order->customer_id ?? $order->supplier_id;
        $data['lines'] = $order->lines->map(fn (OrderLine $line): array => $line->only(
            ['product_id', 'quantity', 'unit_price'],
        ))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Order
    {
        return WorkflowForm::save(fn (): Order => app(OrderWorkflow::class)->saveDraft(
            auth()->user(),
            $record->type,
            (int) ($data['party_id'] ?? $record->supplier_id),
            $data['order_date'],
            $data['lines'],
            $record,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return OrderResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
