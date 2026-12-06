<?php

namespace App\Filament\Resources\ManufacturingOrders\Pages;

use App\Filament\Resources\ManufacturingOrders\ManufacturingOrderResource;
use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Services\ManufacturingWorkflow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewManufacturingOrder extends ViewRecord
{
    protected static string $resource = ManufacturingOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('編輯草稿'),
            Action::make('confirm')->label('確認製令')->requiresConfirmation()
                ->visible(fn (ManufacturingOrder $record): bool => Gate::allows('confirm', $record))
                ->action(fn (Action $action, ManufacturingOrder $record) => $this->perform($action, '已確認製令', fn () => app(ManufacturingWorkflow::class)->confirmManufacturingOrder(auth()->user(), $record))),
            Action::make('revise')->label('調整用料需求')
                ->visible(fn (ManufacturingOrder $record): bool => Gate::allows('revise', $record))
                ->fillForm(fn (ManufacturingOrder $record): array => ['lines' => $record->lines->map(fn ($line): array => $line->only(['product_id', 'quantity']))->all()])
                ->schema([ManufacturingOrderResource::linesRepeater(), Textarea::make('reason')->label('調整原因')->required()->maxLength(1000)])
                ->action(fn (Action $action, ManufacturingOrder $record, array $data) => $this->perform($action, '已調整用料需求', fn () => app(ManufacturingWorkflow::class)->reviseManufacturingOrder(auth()->user(), $record, $data['lines'], $data['reason']))),
            Action::make('createIssue')->label('建立領料單')
                ->visible(fn (ManufacturingOrder $record): bool => $record->status === 'confirmed' && Gate::allows('create', [MaterialDocument::class, 'issue']))
                ->url(fn (ManufacturingOrder $record): string => MaterialDocumentResource::getUrl('create', ['type' => 'issue', 'manufacturing_order' => $record->id])),
            Action::make('close')->label('結案')->color('warning')->requiresConfirmation()
                ->visible(fn (ManufacturingOrder $record): bool => Gate::allows('close', $record))
                ->action(fn (Action $action, ManufacturingOrder $record) => $this->perform($action, '製令已結案', fn () => app(ManufacturingWorkflow::class)->closeManufacturingOrder(auth()->user(), $record))),
            Action::make('void')->label('作廢')->color('danger')->requiresConfirmation()
                ->visible(fn (ManufacturingOrder $record): bool => Gate::allows('void', $record))
                ->action(fn (Action $action, ManufacturingOrder $record) => $this->perform($action, '製令已作廢', fn () => app(ManufacturingWorkflow::class)->voidManufacturingOrder(auth()->user(), $record))),
        ];
    }

    private function perform(Action $action, string $message, \Closure $operation): void
    {
        WorkflowForm::run($action, $message, $operation);
        $this->redirect(ManufacturingOrderResource::getUrl('view', ['record' => $this->getRecord()]));
    }
}
