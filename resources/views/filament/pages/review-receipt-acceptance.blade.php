<x-filament-panels::page>
    <x-filament::section :heading="'採購單 '.$orderNumber">
        @if ($this->hasExcess())
            <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">部分品項的累計收料超過訂購量。請由倉管作廢並重建有誤的收料單，再依退回或補單流程處理超量。</p>
        @elseif (! $this->canComplete())
            <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">所有品項收齊並確認收料後才能驗收。若供應商確定短交，請先由採購調減訂購量。</p>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-start text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        @foreach (['品號與品名', '單位', '訂購量', '已收待驗量', '尚未收到量', '已入庫量'] as $label)
                            <th class="px-3 py-2 text-start" scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach (($comparison['items'] ?? []) as $item)
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            @foreach (['product', 'unit', 'ordered', 'received', 'outstanding', 'processed'] as $field)
                                <td class="px-3 py-2">{{ $item[$field] }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <x-filament::section heading="本次入庫批次">
        @forelse (($comparison['receipts'] ?? []) as $receipt)
            <div class="border-b border-gray-200 py-3 text-sm dark:border-white/10">
                <p class="font-medium">{{ $receipt['number'] }} · {{ $receipt['warehouse'] }}</p>
                <ul class="mt-2 space-y-1">
                    @foreach ($receipt['lines'] as $line)
                        <li>{{ $line['product'] }} · {{ $line['quantity'] }} {{ $line['unit'] }}</li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p class="text-sm text-gray-600 dark:text-gray-300">目前沒有已確認的收料單。</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
