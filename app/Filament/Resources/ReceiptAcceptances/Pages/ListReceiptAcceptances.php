<?php

namespace App\Filament\Resources\ReceiptAcceptances\Pages;

use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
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
                ->modalSubmitActionLabel('核對收料')
                ->authorize(fn (): bool => Gate::allows('create', ReceiptAcceptance::class))
                ->schema([
                    Select::make('order_id')
                        ->label('採購單')
                        ->searchable()
                        ->options(fn (): array => $this->orderOptions())
                        ->getSearchResultsUsing(fn (string $search): array => $this->orderOptions($search))
                        ->getOptionLabelUsing(fn ($value): ?string => $this->orderOptions(orderId: $value)[$value] ?? null)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->redirect(ReceiptAcceptanceResource::getUrl('review', ['order' => $data['order_id']]))),
        ];
    }

    private function orderOptions(string $search = '', int|string|null $orderId = null): array
    {
        Gate::authorize('create', ReceiptAcceptance::class);

        return Order::query()->where('type', 'purchase')->where('status', 'confirmed')
            ->whereHas('inventoryDocuments', fn (Builder $query) => $query->where('type', 'receipt')
                ->where('status', InventoryDocument::PENDING_POST))
            ->when($orderId !== null, fn (Builder $query) => $query->whereKey($orderId))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('number', "%{$search}%")->orWhereLike('party_name', "%{$search}%")))
            ->latest('id')->limit(30)->get(['id', 'number', 'party_name'])
            ->mapWithKeys(fn (Order $order): array => [$order->id => $order->number.' / '.$order->party_name])->all();
    }
}
