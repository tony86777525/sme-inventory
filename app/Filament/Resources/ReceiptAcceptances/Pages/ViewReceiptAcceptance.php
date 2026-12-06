<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ReceiptAcceptance;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewReceiptAcceptance extends ViewRecord
{
    protected static string $resource = ReceiptAcceptanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reverse')
                ->label('沖銷整張驗收單')
                ->color('danger')
                ->authorize(fn (ReceiptAcceptance $record): bool => Gate::allows('reverse', $record))
                ->visible(fn (ReceiptAcceptance $record): bool => $record->accepted_at !== null && $record->reversed_at === null)
                ->modalDescription('本張驗收單的入庫與退料會撤回，明細恢復待處理。另補單產生的驗收單可獨立沖銷，不會連帶撤回。')
                ->schema([Textarea::make('reason')->label('沖銷原因')->required()->maxLength(1000)])
                ->action(function (Action $action, ReceiptAcceptance $record, array $data): void {
                    WorkflowForm::run($action, '已沖銷整張驗收單', fn () => app(InventoryWorkflow::class)->reverseAcceptance(
                        auth()->user(), $record, $data['reason'],
                    ));
                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $record]));
                }),
        ];
    }
}
