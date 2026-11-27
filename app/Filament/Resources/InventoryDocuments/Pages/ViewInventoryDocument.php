<?php

namespace App\Filament\Resources\InventoryDocuments\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\ReceiptAcceptance;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewInventoryDocument extends ViewRecord
{
    protected static string $resource = InventoryDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('編輯草稿'),
            Action::make('confirmReceipt')
                ->label('確認收料單')
                ->visible(fn (InventoryDocument $record): bool => $record->type === 'receipt' && $record->status === 'draft')
                ->authorize(fn (InventoryDocument $record): bool => Gate::allows('confirmReceipt', $record))
                ->requiresConfirmation()
                ->modalDescription('確認後交由採購核對過帳。確認收料單時庫存與未交量不變。')
                ->action(function (Action $action, InventoryDocument $record): void {
                    WorkflowForm::run($action, '已確認收料單，等待採購過帳', fn () => app(InventoryWorkflow::class)->confirmReceipt(
                        auth()->user(), $record,
                    ));
                    $this->redirect(InventoryDocumentResource::getUrl('view', ['record' => $record]));
                }),
            Action::make('void')
                ->label(fn (InventoryDocument $record): string => $record->status === InventoryDocument::PENDING_POST ? '作廢收料單' : '作廢草稿')
                ->color('danger')
                ->visible(fn (InventoryDocument $record): bool => $record->canBeVoided())
                ->authorize(fn (InventoryDocument $record): bool => Gate::allows('void', $record))
                ->schema([Textarea::make('reason')->label('作廢原因')->required()->maxLength(1000)])
                ->action(function (Action $action, InventoryDocument $record, array $data): void {
                    WorkflowForm::run($action, '已作廢草稿', fn () => app(InventoryWorkflow::class)->void(
                        auth()->user(), $record, $data['reason'],
                    ));
                    $this->redirect(InventoryDocumentResource::getUrl('view', ['record' => $record]));
                }),
            Action::make('post')
                ->label('過帳')
                ->visible(fn (InventoryDocument $record): bool => $record->type !== 'receipt' && $record->readyToPost())
                ->authorize(fn (InventoryDocument $record): bool => Gate::allows('post', $record))
                ->requiresConfirmation()
                ->modalDescription('過帳將更新庫存與來源訂單的未交量。請確認本次處理數量。')
                ->action(function (Action $action, InventoryDocument $record): void {
                    WorkflowForm::run($action, '已過帳', fn () => app(InventoryWorkflow::class)->post(auth()->user(), $record));
                    $this->redirect(InventoryDocumentResource::getUrl('view', ['record' => $record]));
                }),
            Action::make('createAcceptance')
                ->label('建立驗收單')
                ->visible(fn (InventoryDocument $record): bool => $record->type === 'receipt' && $record->readyToPost() && $record->acceptance === null)
                ->authorize(fn (): bool => Gate::allows('create', ReceiptAcceptance::class))
                ->action(function (Action $action, InventoryDocument $record): void {
                    $acceptance = WorkflowForm::run($action, '已建立驗收單', fn () => app(InventoryWorkflow::class)->createAcceptance(auth()->user(), $record));
                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]));
                }),
            Action::make('viewAcceptance')
                ->label('查看驗收單')
                ->visible(fn (InventoryDocument $record): bool => $record->acceptance !== null && Gate::allows('view', $record->acceptance))
                ->url(fn (InventoryDocument $record): ?string => $record->acceptance
                    ? ReceiptAcceptanceResource::getUrl('view', ['record' => $record->acceptance]) : null),
            Action::make('reverse')
                ->label('沖銷原單')
                ->color('danger')
                ->visible(fn (InventoryDocument $record): bool => $record->status === 'posted' && $record->type !== 'reversal')
                ->authorize(fn (InventoryDocument $record): bool => Gate::allows('reverse', $record))
                ->schema([Textarea::make('reason')->label('沖銷原因')->required()->maxLength(1000)])
                ->action(function (Action $action, InventoryDocument $record, array $data): void {
                    $reversal = WorkflowForm::run($action, '已沖銷原單', fn () => app(InventoryWorkflow::class)->reverse(
                        auth()->user(), $record, $data['reason'],
                    ));
                    $this->redirect(InventoryDocumentResource::getUrl('view', ['record' => $reversal]));
                }),
        ];
    }
}
