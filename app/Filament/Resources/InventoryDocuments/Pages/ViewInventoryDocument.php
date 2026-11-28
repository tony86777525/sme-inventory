<?php

namespace App\Filament\Resources\InventoryDocuments\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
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
                ->modalDescription('確認後列入已收待驗量。採購單收齊並驗收後，各批才會入庫。')
                ->action(function (Action $action, InventoryDocument $record): void {
                    WorkflowForm::run($action, '已確認收料單，等待採購驗收', fn () => app(InventoryWorkflow::class)->confirmReceipt(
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
            Action::make('viewAcceptance')
                ->label('查看驗收單')
                ->visible(function (InventoryDocument $record): bool {
                    $acceptance = $record->acceptance ?? $record->legacyAcceptance;

                    return $acceptance !== null && Gate::allows('view', $acceptance);
                })
                ->url(function (InventoryDocument $record): ?string {
                    $acceptance = $record->acceptance ?? $record->legacyAcceptance;

                    return $acceptance ? ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]) : null;
                }),
            Action::make('reverse')
                ->label('沖銷原單')
                ->color('danger')
                ->visible(fn (InventoryDocument $record): bool => $record->status === 'posted' && $record->type !== 'reversal'
                    && $record->receipt_acceptance_id === null)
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
