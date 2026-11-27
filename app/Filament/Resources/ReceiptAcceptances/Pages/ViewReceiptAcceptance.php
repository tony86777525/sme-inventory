<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\ReceiptAcceptance;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class ViewReceiptAcceptance extends ViewRecord
{
    protected static string $resource = ReceiptAcceptanceResource::class;

    #[Locked]
    public string $reviewedComparison;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $acceptance = $this->getRecord();
        $this->reviewedComparison = ReceiptAcceptance::comparisonFingerprint(
            $acceptance->comparison ?? $acceptance->currentComparison(),
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('accept')
                ->label('確認驗收入庫')
                ->authorize(fn (ReceiptAcceptance $record): bool => Gate::allows('accept', $record))
                ->visible(fn (ReceiptAcceptance $record): bool => $record->accepted_at === null && $record->receipt->readyToPost())
                ->requiresConfirmation()
                ->modalDescription('請先核對本次實收量。確認後，系統會重新檢查未交量並更新庫存。')
                ->action(function (Action $action, ReceiptAcceptance $record): void {
                    try {
                        WorkflowForm::run($action, '已驗收入庫', fn () => app(InventoryWorkflow::class)->acceptReceipt(
                            auth()->user(), $record, $this->reviewedComparison,
                        ));
                    } catch (Halt) {
                        // Reload the receipt state after a failed check returns it to draft.
                    }

                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $record]));
                }),
        ];
    }
}
