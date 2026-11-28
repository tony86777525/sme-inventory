<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\OrderLine;
use App\Services\OrderWorkflow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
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
                ->modalDescription(fn (Order $record): string => $record->type === 'purchase'
                    ? '確認後鎖定品項、單價與供應商。短交確定不補貨時，可由採購調減訂購量。'
                    : '確認後將鎖定品項、數量、單價與往來對象。')
                ->action(function (Action $action, Order $record): void {
                    WorkflowForm::run($action, '已確認訂單', fn () => app(OrderWorkflow::class)->confirm(auth()->user(), $record));
                    $this->returnToOrder($record);
                }),
            Action::make('createInventoryDocument')
                ->label(fn (Order $record): string => $record->type === 'purchase' ? '建立收料單' : '建立出貨單')
                ->visible(fn (Order $record): bool => $record->status === 'confirmed'
                    && ($record->type !== 'purchase' || InventoryDocumentResource::remainingLines($record) !== []))
                ->authorize(fn (Order $record): bool => Gate::allows('create', [
                    InventoryDocument::class, $record->type === 'purchase' ? 'receipt' : 'shipment',
                ]))
                ->url(fn (Order $record): string => InventoryDocumentResource::getUrl('create', [
                    'type' => $record->type === 'purchase' ? 'receipt' : 'shipment',
                    'order' => $record->getKey(),
                ])),
            Action::make('reducePurchaseQuantities')
                ->label('調減訂購量')
                ->visible(fn (Order $record): bool => $record->type === 'purchase' && $record->status === 'confirmed')
                ->authorize(fn (Order $record): bool => Gate::allows('reducePurchaseQuantities', $record))
                ->modalDescription('供應商確定不再補貨時，填寫新的訂購量。採購仍須驗收已收品項。')
                ->schema(fn (Order $record): array => [
                    ...$record->lines->map(fn (OrderLine $line) => WorkflowForm::decimal("quantities.{$line->id}", 0.001)
                        ->label("{$line->product_sku} {$line->product_name}")
                        ->helperText("目前訂購量 {$line->quantity} {$line->unit}")
                        ->minValue(0)->maxValue($line->quantity)->required()->default($line->quantity))->all(),
                    Textarea::make('reason')->label('調減原因')->required()->maxLength(1000),
                ])
                ->action(function (Action $action, Order $record, array $data): void {
                    WorkflowForm::run($action, '已調減訂購量', fn () => app(OrderWorkflow::class)->reducePurchaseQuantities(
                        auth()->user(), $record, $data['quantities'], $data['reason'],
                    ));
                    $this->returnToOrder($record);
                }),
            Action::make('createSupplement')
                ->label('建立補單')
                ->visible(fn (Order $record): bool => $record->type === 'purchase'
                    && in_array($record->status, ['confirmed', 'fulfilled', 'closed'], true))
                ->authorize(fn (Order $record): bool => Gate::allows('supplement', $record))
                ->modalDescription(fn (Order $record): string => "原採購單 {$record->number}，供應商 {$record->party_name}。")
                ->schema([
                    Select::make('kind')->label('補單類型')->options(OrderResource::SUPPLEMENT_LABELS)
                        ->default(Order::PAID_SUPPLEMENT)->live()->required(),
                    DatePicker::make('order_date')->label('單據日期')->default(today())->required(),
                    Repeater::make('lines')->label('補單品項')->minItems(1)->reorderable(false)->columns(3)->schema([
                        WorkflowForm::product()->required(),
                        WorkflowForm::decimal('quantity', 0.001)->label('補單數量')->minValue(0.001)->required(),
                        WorkflowForm::decimal('unit_price', 0.0001)->label('未稅單價')->minValue(0.0001)
                            ->hidden(fn (Get $get): bool => $get('../../kind') === Order::GIFT_SUPPLEMENT)
                            ->required(),
                    ])->addActionLabel('新增品項'),
                ])
                ->action(function (Action $action, Order $record, array $data): void {
                    $supplement = WorkflowForm::run($action, '已建立補單草稿', fn (): Order => app(OrderWorkflow::class)->saveDraft(
                        auth()->user(), 'purchase', $record->supplier_id, $data['order_date'], $data['lines'],
                        supplementOf: $record, supplementKind: $data['kind'],
                    ));
                    $this->returnToOrder($supplement);
                }),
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
