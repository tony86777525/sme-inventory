<x-filament-panels::page>
    @once
        <style>
            .receipt-review-scroll { overflow-x: auto; }
            .purchase-comparison { margin-bottom: 20px; }
            .receipt-review-table.purchase-comparison-table { min-width: 880px; }
            .receipt-review-table.purchase-comparison-table col:nth-child(1) { width: auto; }
            .receipt-review-table.purchase-comparison-table col:nth-child(n+2) { width: 140px; }
            .receipt-review-table.purchase-comparison-table th:first-child { text-align: left; }
            .receipt-review-table.purchase-comparison-table thead th:nth-child(n+2) { text-align: right; }
            .receipt-review-table { width: 100%; min-width: 760px; border-collapse: collapse; table-layout: fixed; font-size: 14px; }
            .receipt-review-table col:nth-child(1) { width: auto; }
            .receipt-review-table col:nth-child(2) { width: 140px; }
            .receipt-review-table col:nth-child(3) { width: 200px; }
            .receipt-review-table col:nth-child(4) { width: 220px; }
            .receipt-review-table thead { background: #f9fafb; }
            .receipt-review-table th, .receipt-review-table td { padding: 16px; text-align: left; vertical-align: middle; }
            .receipt-review-table thead th { padding-top: 12px; padding-bottom: 12px; font-weight: 500; color: #6b7280; white-space: nowrap; }
            .receipt-review-table tbody tr { border-top: 1px solid #e5e7eb; }
            .receipt-review-table .receipt-review-product { line-height: 1.6; overflow-wrap: anywhere; }
            .receipt-review-sku { display: block; font-weight: 600; }
            .receipt-review-name { display: block; font-weight: 400; color: #6b7280; }
            .receipt-review-quantity { white-space: nowrap; font-variant-numeric: tabular-nums; text-align: right !important; }
            .receipt-review-table .fi-input-wrp { width: 100%; }
            .receipt-review-help { line-height: 1.8; }
            .dark .receipt-review-table thead { background: rgba(255, 255, 255, .04); }
            .dark .receipt-review-table tbody tr { border-color: rgba(255, 255, 255, .1); }
            .dark .receipt-review-table thead th, .dark .receipt-review-name { color: #9ca3af; }
            @media (max-width: 900px) {
                .receipt-review-table th, .receipt-review-table td { padding: 12px; }
                .receipt-review-table col:nth-child(3) { width: 180px; }
                .receipt-review-table col:nth-child(4) { width: 200px; }
            }
        </style>
    @endonce
    <x-filament::section :heading="'採購單 '.$orderNumber">
        <div class="receipt-review-scroll purchase-comparison">
            <table class="receipt-review-table purchase-comparison-table" aria-label="採購單品項">
                <colgroup><col><col><col><col><col><col></colgroup>
                <thead>
                    <tr>
                        @foreach (['採購品號與品名', '訂購數量', '已履約數量', '待履約數量', '單價 NT$', '未稅金額 NT$'] as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($purchaseLines as $purchaseLine)
                        <tr>
                            <th class="receipt-review-product" scope="row">
                                <span class="receipt-review-sku">{{ $purchaseLine->product_sku }}</span>
                                <span class="receipt-review-name">{{ $purchaseLine->product_name }}</span>
                            </th>
                            <td class="receipt-review-quantity">{{ $purchaseLine->quantity }} {{ $purchaseLine->unit }}</td>
                            <td class="receipt-review-quantity">{{ $purchaseLine->processed_quantity }} {{ $purchaseLine->unit }}</td>
                            <td class="receipt-review-quantity">{{ $purchaseLine->remaining_quantity }} {{ $purchaseLine->unit }}</td>
                            <td class="receipt-review-quantity">{{ $purchaseLine->unit_price }}</td>
                            <td class="receipt-review-quantity">{{ $purchaseLine->amount }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="receipt-review-help">請確認所選收料單的全部明細、處理方式及入庫倉庫。另補單會自動建立採購單並完成驗收入庫；退料不入庫。</p>
        @if ($warehouses === [])
            <p class="mt-2">目前沒有啟用的倉庫。請由主管或管理員到「庫存 → 倉別」建立並啟用倉庫。</p>
        @endif

    </x-filament::section>
    <x-filament::section heading="選擇收料單">
        {{ $this->receiptSelectionForm }}
    </x-filament::section>
    @forelse ($selectedReceipts as $receipt)
        <x-filament::section :heading="'收料單 '.$receipt['number']" wire:key="receipt-{{ $receipt['id'] }}">
            <div class="receipt-review-scroll">
                <table class="receipt-review-table">
                    <colgroup><col><col><col><col></colgroup>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            @foreach (['品號與品名', '實收數量', '處理方式', '入庫倉庫'] as $label)
                                <th class="px-3 py-2 text-start" scope="col">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($receipt['lines'] as $line)
                            @php
                                $id = $line['id'];
                            @endphp
                            <tr wire:key="receipt-line-{{ $id }}">
                                <th class="receipt-review-product" scope="row">
                                    @php([$sku, $name] = array_pad(explode(' ', $line['product'], 2), 2, ''))
                                    <span class="receipt-review-sku">{{ $sku }}</span>
                                    <span class="receipt-review-name">{{ $name }}</span>
                                </th>
                                <td class="receipt-review-quantity">{{ $line['quantity'] }} {{ $line['unit'] }}</td>
                                <td class="px-3 py-2">
                                    @if ($line['handling'] === 'gift')
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select wire:model.live="selection.{{ $id }}.handling" :aria-label="$line['product'].'超量處理方式'">
                                                @foreach (['gift', 'increase', 'defer', 'return'] as $handling)
                                                    <option value="{{ $handling }}">{{ $handlingLabels[$handling] }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                    @else
                                        {{ $handlingLabels[$line['handling']] }}
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    @if (($selection[$id]['handling'] ?? null) === 'return')
                                        不入庫
                                    @else
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select wire:model.live="selection.{{ $id }}.warehouse_id" :aria-label="$line['product'].'入庫倉庫'">
                                                <option value="">選擇倉庫</option>
                                                @foreach ($warehouses as $warehouseId => $name)
                                                    <option value="{{ $warehouseId }}">{{ $name }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @empty
        <p>{{ $receipts === [] ? '這張採購單目前沒有可驗收的明細。' : '請選擇本次驗收的收料單。' }}</p>
    @endforelse
</x-filament-panels::page>
