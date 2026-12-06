<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Filament\Resources\WorkflowForm;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
use App\Models\Warehouse;
use App\Services\InventoryWorkflow;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
    public array $receipts = [];

    public array $selectedReceiptIds = [];

    public array $selection = [];

    public function mount(int $order): void
    {
        Gate::authorize('create', ReceiptAcceptance::class);
        $record = Order::query()->where('type', 'purchase')->findOrFail($order);
        $this->orderId = $record->id;
        $this->orderNumber = $record->number;
        $this->receipts = app(InventoryWorkflow::class)->previewPurchaseAcceptance(auth()->user(), $record)['receipts'];

        foreach ($this->receipts as $receipt) {
            foreach ($receipt['lines'] as $line) {
                $this->selection[$line['id']] = [
                    'handling' => $line['handling'] === 'supplement' ? 'supplement' : $line['suggested_handling'],
                    'warehouse_id' => null,
                ];
            }
        }
    }

    protected function getViewData(): array
    {
        return [
            'selectedReceipts' => $this->selectedReceipts(),
            'purchaseLines' => Order::query()->findOrFail($this->orderId)->lines()->get(),
            'warehouses' => Warehouse::options(),
            'orderUrl' => OrderResource::getUrl('view', ['record' => $this->orderId]),
            'handlingLabels' => ReceiptAcceptanceResource::HANDLING_LABELS,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('返回驗收單列表')->color('gray')->url(ReceiptAcceptanceResource::getUrl('index')),
            Action::make('accept')
                ->label('確認驗收')
                ->authorize(fn (): bool => Gate::allows('create', ReceiptAcceptance::class))
                ->disabled(fn (): bool => ! $this->canComplete())
                ->requiresConfirmation()
                ->modalDescription('選入收料單的全部待處理明細會一併處理。另補單會自動建立採購單並驗收入庫；退料不入庫。')
                ->action(function (Action $action): void {
                    $acceptance = WorkflowForm::run($action, '已完成驗收', fn () => app(InventoryWorkflow::class)->acceptPurchase(
                        auth()->user(), Order::query()->findOrFail($this->orderId), $this->acceptanceLines(),
                    ));
                    $this->redirect(ReceiptAcceptanceResource::getUrl('view', ['record' => $acceptance]));
                }),
        ];
    }

    public function receiptSelectionForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('selectedReceiptIds')
                ->label('本次驗收收料單')
                ->placeholder('選擇收料單')
                ->multiple()
                ->searchable()
                ->preload()
                ->live()
                ->options(collect($this->receipts)->mapWithKeys(fn (array $receipt): array => [
                    $receipt['id'] => $receipt['number'],
                ])->all())
                ->required()
                ->helperText('請先選擇一張收料單，可追加其他收料單。選入的全部待處理明細都會一併處理。'),
        ]);
    }

    private function selectedReceipts(): array
    {
        return array_values(array_filter($this->receipts, fn (array $receipt): bool => in_array(
            (string) $receipt['id'], array_map('strval', array_filter($this->selectedReceiptIds, fn (mixed $id): bool => is_int($id) || is_string($id))), true,
        )));
    }

    private function acceptanceLines(bool $validate = true): array
    {
        if ($validate) {
            Validator::make(['selectedReceiptIds' => $this->selectedReceiptIds], [
                'selectedReceiptIds' => ['required', 'array', 'min:1'],
                'selectedReceiptIds.*' => ['required', 'integer', 'distinct', Rule::in(array_column($this->receipts, 'id'))],
            ], [
                'selectedReceiptIds.required' => '請至少選擇一張收料單。',
                'selectedReceiptIds.*.in' => '請選擇此採購單可驗收的收料單。',
            ])->validate();
        }

        $rows = [];
        foreach ($this->selectedReceipts() as $receipt) {
            foreach ($receipt['lines'] as $line) {
                $choice = $this->selection[$line['id']] ?? [];
                $rows[] = [
                    'receipt_line_id' => $line['id'],
                    'handling' => $choice['handling'] ?? null,
                    'warehouse_id' => ($choice['handling'] ?? null) === 'return' ? null : ($choice['warehouse_id'] ?? null),
                ];
            }
        }

        return $rows;
    }

    public function canComplete(): bool
    {
        if (Validator::make(['selectedReceiptIds' => $this->selectedReceiptIds], [
            'selectedReceiptIds' => ['required', 'array', 'min:1'],
            'selectedReceiptIds.*' => ['required', 'integer', 'distinct', Rule::in(array_column($this->receipts, 'id'))],
        ])->fails()) {
            return false;
        }

        $rows = collect($this->acceptanceLines(validate: false));

        return $rows->isNotEmpty()
            && $rows->every(fn (array $choice): bool => filled($choice['handling']))
            && $rows->every(fn (array $choice): bool => $choice['handling'] === 'return' || filled($choice['warehouse_id']));
    }
}
