<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\InventoryDocument;
use App\Models\ReceiptAcceptance;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ListReceiptAcceptances extends ListRecords
{
    protected static string $resource = ReceiptAcceptanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createAcceptance')
                ->label('新增驗收單')
                ->authorize(fn (): bool => Gate::allows('create', ReceiptAcceptance::class))
                ->schema([
                    Select::make('receipt_id')
                        ->label('待過帳收料單')
                        ->searchable()
                        ->options(fn (): array => $this->receiptOptions())
                        ->getSearchResultsUsing(fn (string $search): array => $this->receiptOptions($search))
                        ->getOptionLabelUsing(fn ($value): ?string => $this->receiptOptions(receiptId: $value)[$value] ?? null)
                        ->required(),
                ])
                ->action(function (Action $action, array $data): void {
                    $receipt = InventoryDocument::query()->findOrFail($data['receipt_id']);
                    $acceptance = WorkflowForm::run($action, '已建立驗收單', fn () => app(InventoryWorkflow::class)->createAcceptance(
                        auth()->user(), $receipt,
                    ));
                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]));
                }),
        ];
    }

    private function receiptOptions(string $search = '', int|string|null $receiptId = null): array
    {
        Gate::authorize('create', ReceiptAcceptance::class);

        return InventoryDocument::query()->with('order')
            ->where('type', 'receipt')
            ->where('status', InventoryDocument::PENDING_POST)
            ->whereDoesntHave('acceptance')
            ->whereRelation('order', 'status', 'confirmed')
            ->when($receiptId !== null, fn (Builder $query) => $query->whereKey($receiptId))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('number', "%{$search}%")
                ->orWhereHas('order', fn (Builder $order) => $order->whereLike('number', "%{$search}%"))))
            ->latest('id')->limit(30)->get()
            ->mapWithKeys(fn (InventoryDocument $receipt): array => [
                $receipt->id => $receipt->number.' / '.$receipt->order->number,
            ])->all();
    }
}
