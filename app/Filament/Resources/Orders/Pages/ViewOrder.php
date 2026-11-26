<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Services\OrderWorkflow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('編輯草稿'),
            Action::make('confirm')
                ->label('確認訂單')
                ->visible(fn (Order $record): bool => $record->status === 'draft')
                ->authorize(fn (Order $record): bool => Gate::allows('confirm', $record))
                ->requiresConfirmation()
                ->modalDescription('確認後將鎖定品項、數量、單價與往來對象。')
                ->action(function (Action $action, Order $record): void {
                    WorkflowForm::run($action, '已確認訂單', fn () => app(OrderWorkflow::class)->confirm(auth()->user(), $record));
                    $this->returnToOrder($record);
                }),
            Action::make('createInventoryDocument')
                ->label(fn (Order $record): string => $record->type === 'purchase' ? '建立入庫單' : '建立出貨單')
                ->visible(fn (Order $record): bool => $record->status === 'confirmed')
                ->authorize(fn (Order $record): bool => Gate::allows('create', [
                    InventoryDocument::class, $record->type === 'purchase' ? 'receipt' : 'shipment',
                ]))
                ->url(fn (Order $record): string => InventoryDocumentResource::getUrl('create', [
                    'type' => $record->type === 'purchase' ? 'receipt' : 'shipment',
                    'order' => $record->getKey(),
                ])),
            Action::make('close')
                ->label('結清未交量')
                ->color('warning')
                ->visible(fn (Order $record): bool => $record->status === 'confirmed')
                ->authorize(fn (Order $record): bool => Gate::allows('close', $record))
                ->schema([Textarea::make('reason')->label('結清原因')->required()->maxLength(1000)])
                ->action(function (Action $action, Order $record, array $data): void {
                    WorkflowForm::run($action, '已結清未交量', fn () => app(OrderWorkflow::class)->close(
                        auth()->user(), $record, $data['reason'],
                    ));
                    $this->returnToOrder($record);
                }),
            Action::make('void')
                ->label('作廢訂單')
                ->color('danger')
                ->visible(fn (Order $record): bool => $record->status === 'draft'
                    || ($record->status === 'confirmed' && ! $record->lines()->where('processed_quantity', '>', 0)->exists()))
                ->authorize(fn (Order $record): bool => Gate::allows('void', $record))
                ->schema([Textarea::make('reason')->label('作廢原因')->required()->maxLength(1000)])
                ->action(function (Action $action, Order $record, array $data): void {
                    WorkflowForm::run($action, '已作廢訂單', fn () => app(OrderWorkflow::class)->void(
                        auth()->user(), $record, $data['reason'],
                    ));
                    $this->returnToOrder($record);
                }),
        ];
    }

    private function returnToOrder(Order $order): void
    {
        $this->redirect(OrderResource::getUrl('view', ['record' => $order]));
    }
}
