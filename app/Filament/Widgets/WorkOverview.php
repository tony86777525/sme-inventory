<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\InventoryReports;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\StockBalance;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

class WorkOverview extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return Gate::allows('viewAny', Order::class) || Gate::allows('viewStockReports');
    }

    protected function getStats(): array
    {
        $stats = [];
        foreach (['purchase' => '待入庫訂單', 'sales' => '待出貨訂單'] as $type => $label) {
            if (Gate::allows('viewType', [Order::class, $type])) {
                $stats[] = Stat::make($label, Order::query()->where('type', $type)->where('status', 'confirmed')->count())
                    ->icon($type === 'purchase' ? Heroicon::OutlinedArrowDownTray : Heroicon::OutlinedTruck)
                    ->url(OrderResource::getUrl('index', ['tab' => $type, 'filters' => ['status' => ['value' => 'confirmed']]]));
            }
        }

        if (Gate::allows('postReceipt', InventoryDocument::class)) {
            $stats[] = Stat::make('待驗收採購單', InventoryDocument::query()
                ->where('type', 'receipt')->where('status', InventoryDocument::PENDING_POST)->distinct()->count('order_id'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->url(ReceiptAcceptanceResource::getUrl('index'));
        }

        if (Gate::allows('viewStockReports')) {
            $stats[] = Stat::make('庫存品號', StockBalance::query()->distinct()->count('product_id'))
                ->icon(Heroicon::OutlinedArchiveBox)
                ->url(InventoryReports::getUrl());
        }

        return $stats;
    }
}
