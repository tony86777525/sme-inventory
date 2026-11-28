<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ReviewReceiptAcceptance extends Page
{
    protected static string $resource = ReceiptAcceptanceResource::class;

    protected static ?string $title = '核對採購收料';

    protected string $view = 'filament.pages.review-receipt-acceptance';

    #[Locked]
    public int $orderId;

    #[Locked]
    public string $orderNumber;

    #[Locked]
    public array $comparison = [];

    public function mount(int $order): void
    {
        Gate::authorize('create', ReceiptAcceptance::class);
        $record = Order::query()->where('type', 'purchase')->findOrFail($order);
        $this->orderId = $record->id;
        $this->orderNumber = $record->number;

        try {
            $this->comparison = app(InventoryWorkflow::class)->previewPurchaseAcceptance(auth()->user(), $record);
        } catch (ValidationException) {
            $this->redirect(ReceiptAcceptanceResource::getUrl('index'));
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('返回驗收單列表')->color('gray')->url(ReceiptAcceptanceResource::getUrl('index')),
            Action::make('accept')
                ->label('確認驗收入庫')
                ->authorize(fn (): bool => Gate::allows('create', ReceiptAcceptance::class))
                ->disabled(fn (): bool => ! $this->canComplete())
                ->requiresConfirmation()
                ->modalDescription('確認後會成立驗收單，並將各批收料一次過帳到各自的倉別。')
                ->action(function (Action $action): void {
                    $record = Order::query()->findOrFail($this->orderId);
                    try {
                        $acceptance = WorkflowForm::run($action, '已驗收入庫', fn () => app(InventoryWorkflow::class)->acceptPurchase(
                            auth()->user(), $record, ReceiptAcceptance::comparisonFingerprint($this->comparison),
                        ));
                    } catch (Halt) {
                        $this->redirect(ReceiptAcceptanceResource::getUrl('review', ['order' => $this->orderId]));

                        return;
                    }

                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]));
                }),
        ];
    }

    public function canComplete(): bool
    {
        return ! empty($this->comparison['receipts'])
            && collect($this->comparison['items'])->every(fn (array $item): bool => bccomp($item['outstanding'], '0', 3) === 0);
    }

    public function hasExcess(): bool
    {
        return collect($this->comparison['items'] ?? [])
            ->contains(fn (array $item): bool => bccomp($item['outstanding'], '0', 3) < 0);
    }
}
