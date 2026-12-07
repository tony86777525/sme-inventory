<?php

namespace App\Filament\Resources\MaterialDocuments\Pages;

use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\MaterialDocument;
use App\Services\ManufacturingWorkflow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewMaterialDocument extends ViewRecord
{
    protected static string $resource = MaterialDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('編輯申請'),
            Action::make('submit')->label('送出申請')->requiresConfirmation()
                ->visible(fn (MaterialDocument $record): bool => Gate::allows('submit', $record))
                ->modalDescription('送出後由倉管整張確認。如需修改，請由倉管退回。')
                ->action(fn (Action $action, MaterialDocument $record) => $this->perform($action, '已送出申請', fn () => app(ManufacturingWorkflow::class)->submitMaterialDocument(auth()->user(), $record))),
            Action::make('void')->label('取消申請')->color('danger')
                ->visible(fn (MaterialDocument $record): bool => Gate::allows('void', $record))
                ->schema([Textarea::make('reason')->label('取消原因')->required()->maxLength(1000)])
                ->action(fn (Action $action, MaterialDocument $record, array $data) => $this->perform($action, '已取消申請', fn () => app(ManufacturingWorkflow::class)->voidMaterialDocument(auth()->user(), $record, $data['reason']))),
            Action::make('returnForCorrection')->label('退回修改')->color('warning')
                ->visible(fn (MaterialDocument $record): bool => Gate::allows('returnForCorrection', $record))
                ->schema([Textarea::make('reason')->label('退回原因')->required()->maxLength(1000)])
                ->action(fn (Action $action, MaterialDocument $record, array $data) => $this->perform($action, '已退回修改', fn () => app(ManufacturingWorkflow::class)->returnForCorrection(auth()->user(), $record, $data['reason']))),
            Action::make('confirm')->label(fn (MaterialDocument $record): string => $record->type === 'issue' ? '確認發料' : '確認退料')
                ->visible(fn (MaterialDocument $record): bool => Gate::allows('confirm', $record))->requiresConfirmation()
                ->modalDescription(fn (MaterialDocument $record): string => $record->type === 'issue' ? '依整張申請數量發料並扣除各倉庫存，確認後無法修改。' : '依整張申請數量退回原發料倉庫，確認後無法修改。')
                ->action(fn (Action $action, MaterialDocument $record) => $this->perform($action, $record->type === 'issue' ? '已確認發料' : '已確認退料', fn () => app(ManufacturingWorkflow::class)->confirmMaterialDocument(auth()->user(), $record))),
            Action::make('reverse')->label(fn (MaterialDocument $record): string => $record->type === 'issue' ? '沖銷領料單' : '沖銷退料單')->color('danger')
                ->visible(fn (MaterialDocument $record): bool => $record->status === 'posted' && Gate::allows('reverse', $record))
                ->modalDescription(fn (MaterialDocument $record): string => $record->type === 'issue'
                    ? '整張撤回發料並回補各倉庫存。有已確認退料時，須先沖銷退料。原單保留歷史，不可重新確認。'
                    : '整張撤回退料並扣回各倉庫存，庫存不足時無法沖銷。原單保留歷史，不可重新確認。')
                ->schema([Textarea::make('reason')->label('沖銷原因')->required()->maxLength(1000)])
                ->action(fn (Action $action, MaterialDocument $record, array $data) => $this->perform($action, '已沖銷領退料單', fn () => app(ManufacturingWorkflow::class)->reverseMaterialDocument(auth()->user(), $record, $data['reason']))),
            Action::make('createReturn')->label('建立退料單')->color('gray')
                ->visible(fn (MaterialDocument $record): bool => $record->type === 'issue' && $record->status === 'posted' && Gate::allows('create', [MaterialDocument::class, 'return']))
                ->url(fn (MaterialDocument $record): string => MaterialDocumentResource::getUrl('create', ['type' => 'return', 'return_of' => $record->id])),
        ];
    }

    private function perform(Action $action, string $message, \Closure $operation): void
    {
        WorkflowForm::run($action, $message, $operation);
        $this->redirect(MaterialDocumentResource::getUrl('view', ['record' => $this->getRecord()]));
    }
}
