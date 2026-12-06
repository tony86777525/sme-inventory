<x-filament-panels::page>
    <x-filament::tabs label="庫存查詢類型">
        @foreach (\App\Filament\Pages\InventoryReports::REPORTS as $key => $label)
            @continue($key !== 'pending' && ! auth()->user()->can('viewStockReports'))
            <x-filament::tabs.item :active="$report === $key" tag="a" :href="\App\Filament\Pages\InventoryReports::getUrl(['report' => $key])">
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
