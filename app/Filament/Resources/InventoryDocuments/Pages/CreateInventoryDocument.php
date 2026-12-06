<?php

namespace App\Filament\Resources\InventoryDocuments\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Services\InventoryWorkflow;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Locked;

class CreateInventoryDocument extends CreateRecord
{
    protected static string $resource = InventoryDocumentResource::class;

    #[Locked]
    public ?string $documentType = null;

    public function mount(): void
    {
        $type = request()->query('type');
        $options = InventoryDocumentResource::creatableTypes();
        $this->documentType = is_string($type) && isset($options[$type])
            ? $type
            : (isset($options['receipt']) ? 'receipt' : null);

        parent::mount();

        $orderId = request()->query('order');

        if (! $orderId) {
            return;
        }

        $order = InventoryDocumentResource::findSourceOrder($this->data['type'] ?? null, $orderId, pendingOnly: true);

        if (! $order) {
            Notification::make()->title('無法帶入來源訂單')->body('請選擇可用的來源訂單。')->warning()->send();

            return;
        }

        $this->form->fill(array_replace($this->data, [
            'order_id' => $order->getKey(),
            'lines' => InventoryDocumentResource::remainingLines($order),
        ]));
    }

    protected function handleRecordCreation(array $data): InventoryDocument
    {
        return WorkflowForm::save(fn (): InventoryDocument => app(InventoryWorkflow::class)->saveDraft(
            auth()->user(),
            $data['type'],
            $data['document_date'],
            $data['lines'],
            InventoryDocumentResource::findSourceOrder($data['type'], $data['order_id'] ?? null),
            $data['reason'] ?? null,
            warehouseId: isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
        ), $this->data['lines'] ?? []);
    }

    protected function getRedirectUrl(): string
    {
        return InventoryDocumentResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
