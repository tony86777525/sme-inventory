<?php

namespace App\Filament\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\MaterialDocuments\MaterialDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ReceiptAcceptances\ReceiptAcceptanceResource;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\InventoryMovement;
use App\Models\MaterialDocument;
use App\Models\MaterialDocumentLine;
use App\Models\ReceiptAcceptanceLine;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Support\ReportCsv;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class InventoryReports extends Page implements HasTable
{
    use InteractsWithTable;

    public const REPORTS = [
        'stock' => '現有庫存',
        'movements' => '庫存異動',
        'receipt' => '入庫明細',
        'pending' => '待驗收庫存',
        'issue' => '領料明細',
        'return' => '退料明細',
    ];

    protected static ?string $title = '庫存查詢';

    protected static string|UnitEnum|null $navigationGroup = '庫存';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.inventory-reports';

    #[Locked]
    public string $report = 'stock';

    public static function canAccess(): bool
    {
        return Gate::allows('viewStockReports') || Gate::allows('postReceipt', InventoryDocument::class);
    }

    public function mount(): void
    {
        $report = request()->query('report', Gate::allows('viewStockReports') ? 'stock' : 'pending');
        abort_unless(is_string($report) && isset(self::REPORTS[$report]), 404);
        $this->report = $report;
        $this->authorizeReport();
    }

    private function authorizeReport(): void
    {
        if ($this->report === 'pending' && Gate::allows('postReceipt', InventoryDocument::class)) {
            return;
        }

        Gate::authorize('viewStockReports');
    }

    public function table(Table $table): Table
    {
        $this->authorizeReport();

        return $table
            ->query(fn (): Builder => match ($this->report) {
                'stock' => StockBalance::query()->with(['product', 'warehouse'])
                    ->when(Gate::allows('viewPrices', 'receipt'), fn (Builder $query) => $query->addSelect([
                        'receipt_unit_cost' => ReceiptAcceptanceLine::query()->posting()
                            ->selectRaw('ROUND(1.0 * SUM(amount) / NULLIF(SUM(quantity), 0), 4)')
                            ->whereColumn('product_id', 'stock_balances.product_id')
                            ->whereColumn('warehouse_id', 'stock_balances.warehouse_id')
                            ->whereHas('acceptance', fn (Builder $q) => $q->whereNull('reversed_at')),
                    ])),
                'pending' => InventoryDocumentLine::query()->with(['document.order', 'supplementOrderLine.order'])
                    ->where('processing_status', 'pending')
                    ->whereHas('document', fn (Builder $query) => $query
                        ->where('type', 'receipt')->where('status', InventoryDocument::PENDING_POST)),
                'receipt' => ReceiptAcceptanceLine::query()->posting()->with(['acceptance.order', 'receiptLine.document', 'warehouse']),
                'movements' => InventoryMovement::query()->with([
                    'acceptanceLine.acceptance', 'acceptanceLine.receiptLine', 'documentLine.document', 'materialLine.document',
                    'original.materialLine.document', 'original.documentLine.document', 'reversal.documentLine.document', 'user', 'warehouse', 'product',
                ]),
                'issue', 'return' => MaterialDocumentLine::query()->with(['document.manufacturingOrder', 'document.creator', 'warehouse'])
                    ->whereHas('document', fn (Builder $query) => $query->where('type', $this->report)->where('status', 'posted')),
            })
            ->queryStringIdentifier($this->report)
            ->emptyStateHeading('沒有符合條件的資料')
            ->defaultSort(match ($this->report) {
                'stock' => 'product_id',
                'movements' => 'posted_at',
                default => 'id',
            }, $this->report === 'stock' ? 'asc' : 'desc')
            ->columns($this->columns())
            ->filters($this->filters())
            ->deferFilters(false)
            ->headerActions([
                Action::make('exportCsv')
                    ->label('匯出 CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (): bool => Gate::allows('exportStockReports'))
                    ->action(fn (): StreamedResponse => $this->exportCsv()),
            ]);
    }

    private function columns(): array
    {
        if ($this->report === 'stock') {
            return [
                TextColumn::make('product.sku')->label('品號')->searchable()->sortable(),
                TextColumn::make('product.name')->label('子件')->searchable(),
                TextColumn::make('product.unit')->label('單位'),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('quantity')->label('現有量')->sortable(),
                TextColumn::make('receipt_unit_cost')->label('平均驗收入庫單價 NT$')->numeric(decimalPlaces: 4)
                    ->visible(fn (): bool => Gate::allows('viewPrices', 'receipt')),
            ];
        }

        if ($this->report === 'pending') {
            return [
                TextColumn::make('document.document_date')->label('收料日期')->date('Y-m-d'),
                TextColumn::make('document.number')->label('收料單號')->searchable()
                    ->url(fn (InventoryDocumentLine $record): string => InventoryDocumentResource::getUrl('view', ['record' => $record->document])),
                TextColumn::make('document.order.number')->label('原採購單號')->searchable()
                    ->url(fn (InventoryDocumentLine $record): string => OrderResource::getUrl('view', ['record' => $record->document->order])),
                TextColumn::make('product_sku')->label('品號')->searchable(),
                TextColumn::make('product_name')->label('子件')->searchable(),
                TextColumn::make('quantity')->label('待驗收量'),
                TextColumn::make('unit')->label('單位'),
                TextColumn::make('receipt_kind')->label('處理方式')->formatStateUsing(fn (string $state): string => self::pendingKind($state)),
                TextColumn::make('supplementOrderLine.order.number')->label('補單單號')->placeholder('—'),
            ];
        }

        if ($this->report === 'receipt') {
            return [
                TextColumn::make('acceptance.accepted_at')->label('驗收日期')->date('Y-m-d'),
                TextColumn::make('acceptance.number')->label('驗收單號')->searchable()
                    ->url(fn (ReceiptAcceptanceLine $record): ?string => Gate::allows('view', $record->acceptance)
                        ? ReceiptAcceptanceResource::getUrl('view', ['record' => $record->acceptance]) : null),
                TextColumn::make('receiptLine.document.number')->label('收料單號')->searchable()
                    ->url(fn (ReceiptAcceptanceLine $record): string => InventoryDocumentResource::getUrl('view', ['record' => $record->receiptLine->document])),
                TextColumn::make('acceptance.order.number')->label('採購單號')->searchable()
                    ->url(fn (ReceiptAcceptanceLine $record): string => OrderResource::getUrl('view', ['record' => $record->acceptance->order])),
                TextColumn::make('acceptance.order.party_name')->label('供應商')->searchable(),
                TextColumn::make('receiptLine.product_sku')->label('品號')->searchable(),
                TextColumn::make('receiptLine.product_name')->label('子件')->searchable(),
                TextColumn::make('quantity')->label('數量'),
                TextColumn::make('receiptLine.unit')->label('單位'),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('status')->label('狀態')->state(fn (ReceiptAcceptanceLine $record): string => $record->acceptance->reversed_at ? '已沖銷' : '已過帳'),
                TextColumn::make('unit_price')->label('單價 NT$')->visible(fn (): bool => Gate::allows('viewPrices', 'receipt')),
                TextColumn::make('amount')->label('未稅金額 NT$')->visible(fn (): bool => Gate::allows('viewPrices', 'receipt')),
            ];
        }

        if ($this->report === 'movements') {
            return [
                TextColumn::make('posted_at')->label('過帳時間')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('product.sku')->label('品號')->searchable()
                    ->state(fn (InventoryMovement $record): ?string => self::movementLine($record)?->product_sku),
                TextColumn::make('product.name')->label('子件')->searchable()
                    ->state(fn (InventoryMovement $record): ?string => self::movementLine($record)?->product_name),
                TextColumn::make('quantity')->label('增減量'),
                TextColumn::make('unit')->label('單位')->state(fn (InventoryMovement $record): ?string => self::movementLine($record)?->unit),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('document_number')->label('異動單號')
                    ->state(fn (InventoryMovement $record): ?string => self::movementMaterialDocument($record)?->number
                        ?? $record->documentLine?->document?->number ?? $record->acceptanceLine?->acceptance?->number)
                    ->url(fn (InventoryMovement $record): ?string => self::movementMaterialDocument($record)
                        ? MaterialDocumentResource::getUrl('view', ['record' => self::movementMaterialDocument($record)])
                        : ($record->documentLine ? InventoryDocumentResource::getUrl('view', ['record' => $record->documentLine->document]) : null)),
                TextColumn::make('movement_type')->label('異動類型')
                    ->state(fn (InventoryMovement $record): string => self::movementType($record)),
                TextColumn::make('movement_status')->label('異動狀態')->badge()
                    ->state(fn (InventoryMovement $record): string => self::movementStatus($record)),
                TextColumn::make('related_document')->label('原單／沖銷單')
                    ->state(fn (InventoryMovement $record): ?string => self::relatedMovementNumber($record))
                    ->url(function (InventoryMovement $record): ?string {
                        $related = $record->original ?? $record->reversal;
                        if ($related && self::movementMaterialDocument($record)) {
                            return MaterialDocumentResource::getUrl('view', ['record' => self::movementMaterialDocument($record)]);
                        }

                        return $related?->documentLine ? InventoryDocumentResource::getUrl('view', ['record' => $related->documentLine->document]) : null;
                    }),
                TextColumn::make('acceptanceLine.acceptance.number')->label('驗收單號')->searchable()
                    ->url(fn (InventoryMovement $record): ?string => $record->acceptanceLine && Gate::allows('view', $record->acceptanceLine->acceptance)
                        ? ReceiptAcceptanceResource::getUrl('view', ['record' => $record->acceptanceLine->acceptance]) : null),
                TextColumn::make('user.name')->label('過帳人員'),
            ];
        }

        return [
            TextColumn::make('document.document_date')->label('單據日期')->date('Y-m-d'),
            TextColumn::make('document.number')->label('單號')->searchable()
                ->url(fn (MaterialDocumentLine $record): string => MaterialDocumentResource::getUrl('view', ['record' => $record->document])),
            TextColumn::make('document.manufacturingOrder.number')->label('製令單號')->searchable()->placeholder('一般領料'),
            TextColumn::make('product_sku')->label('品號')->searchable(),
            TextColumn::make('product_name')->label('子件')->searchable(),
            TextColumn::make('quantity')->label('數量'),
            TextColumn::make('unit')->label('單位'),
            TextColumn::make('warehouse.name')->label('倉庫'),
            TextColumn::make('document.creator.name')->label('申請人'),
        ];
    }

    private static function movementLine(InventoryMovement $movement): ?Model
    {
        return $movement->materialLine ?? $movement->original?->materialLine ?? $movement->documentLine ?? $movement->acceptanceLine?->receiptLine;
    }

    private static function movementMaterialDocument(InventoryMovement $movement): ?MaterialDocument
    {
        return $movement->materialLine?->document ?? $movement->original?->materialLine?->document;
    }

    private static function movementType(InventoryMovement $movement): string
    {
        $material = self::movementMaterialDocument($movement);
        if ($material) {
            return ($movement->reversal_of_id !== null ? '沖銷' : '').MaterialDocumentResource::TYPES[$material->type];
        }
        if ($movement->acceptanceLine) {
            return $movement->reversal_of_id !== null ? '沖銷驗收入庫' : '驗收入庫';
        }

        return InventoryDocumentResource::TYPES[$movement->documentLine?->document?->type] ?? '庫存異動';
    }

    private static function movementStatus(InventoryMovement $movement): string
    {
        if ($movement->reversal_of_id !== null) {
            return '沖銷異動';
        }

        return $movement->reversal ? '已沖銷原異動' : '有效異動';
    }

    private static function relatedMovementNumber(InventoryMovement $movement): ?string
    {
        $related = $movement->original ?? $movement->reversal;
        if ($related && self::movementMaterialDocument($movement)) {
            return self::movementMaterialDocument($movement)->number;
        }

        return $related?->documentLine?->document?->number;
    }

    private function filters(): array
    {
        $warehouse = SelectFilter::make('warehouse_id')->label('倉別')
            ->options(fn (): array => Warehouse::options(activeOnly: false))
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $query, int|string $id): Builder => match ($this->report) {
                    'stock', 'movements', 'receipt', 'issue', 'return' => $query->where('warehouse_id', $id),
                    default => $query->whereRelation('document', 'warehouse_id', $id),
                },
            ));

        if ($this->report === 'pending') {
            return [$this->datesFilter('收料日期', 'document_date', 'document')];
        }

        if ($this->report === 'receipt') {
            return [
                $warehouse,
                $this->datesFilter('驗收日期', 'accepted_at', 'acceptance'),
                SelectFilter::make('document_status')->label('單據狀態')
                    ->options(['posted' => '已過帳', 'reversed' => '已沖銷'])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $value): Builder => $query->whereHas('acceptance', fn (Builder $acceptance) => $value === 'posted'
                            ? $acceptance->whereNull('reversed_at') : $acceptance->whereNotNull('reversed_at')),
                    )),
            ];
        }

        if ($this->report === 'stock') {
            return [
                $warehouse,
                SelectFilter::make('product_status')->label('子件狀態')
                    ->options(['active' => '啟用', 'inactive' => '停用'])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $status): Builder => $query->whereRelation('product', 'is_active', $status === 'active'),
                    )),
            ];
        }

        if ($this->report === 'movements') {
            return [$warehouse, $this->datesFilter('過帳日期', 'posted_at')];
        }

        return [$warehouse, $this->datesFilter('單據日期', 'document_date', 'document')];
    }

    private function datesFilter(string $label, string $column, ?string $relation = null): Filter
    {
        return Filter::make('dates')->label($label)
            ->schema([DatePicker::make('from')->label('起日'), DatePicker::make('until')->label('迄日')])
            ->query(function (Builder $query, array $data) use ($column, $relation): Builder {
                $apply = fn (Builder $query): Builder => $query
                    ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate($column, '>=', $date))
                    ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate($column, '<=', $date));

                return $relation ? $query->whereHas($relation, $apply) : $apply($query);
            });
    }

    private function exportCsv(): StreamedResponse
    {
        Gate::authorize('exportStockReports');
        $rows = $this->getFilteredSortedTableQuery()->lazy(500);

        return match ($this->report) {
            'stock' => $this->exportStock($rows),
            'pending' => ReportCsv::download('pending.csv', ['收料日期', '收料單號', '原採購單號', '品號', '子件', '待驗收量', '單位', '處理方式', '補單單號'], $rows,
                fn (InventoryDocumentLine $row): array => [
                    $row->document->document_date->toDateString(), ReportCsv::text($row->document->number),
                    ReportCsv::text($row->document->order->number), ReportCsv::text($row->product_sku), ReportCsv::text($row->product_name),
                    $row->quantity, ReportCsv::text($row->unit), self::pendingKind($row->receipt_kind), ReportCsv::text($row->supplementOrderLine?->order?->number),
                ]),
            'receipt' => $this->exportReceipts($rows),
            'movements' => ReportCsv::download('movements.csv', ['過帳時間', '品號', '子件', '增減量', '單位', '倉別', '異動單號', '原單／沖銷單', '驗收單號', '過帳人員', '異動類型', '異動狀態'], $rows,
                fn (InventoryMovement $row): array => [
                    $row->posted_at->format('Y-m-d H:i'), ReportCsv::text(self::movementLine($row)?->product_sku),
                    ReportCsv::text(self::movementLine($row)?->product_name), $row->quantity, ReportCsv::text(self::movementLine($row)?->unit),
                    ReportCsv::text($row->warehouse->name),
                    ReportCsv::text(self::movementMaterialDocument($row)?->number ?? $row->documentLine?->document?->number ?? $row->acceptanceLine?->acceptance?->number),
                    ReportCsv::text(self::relatedMovementNumber($row)),
                    ReportCsv::text($row->acceptanceLine?->acceptance->number), ReportCsv::text($row->user->name),
                    self::movementType($row), self::movementStatus($row),
                ]),
            default => $this->exportDocumentLines($rows),
        };
    }

    private function exportStock(iterable $rows): StreamedResponse
    {
        $headers = ['品號', '子件', '單位', '倉別', '現有量'];
        $showCost = Gate::allows('viewPrices', 'receipt');
        if ($showCost) {
            $headers[] = '平均驗收入庫單價 NT$';
        }

        return ReportCsv::download('stock.csv', $headers, $rows, function (StockBalance $row) use ($showCost): array {
            $fields = [
                ReportCsv::text($row->product->sku), ReportCsv::text($row->product->name),
                ReportCsv::text($row->product->unit), ReportCsv::text($row->warehouse->name), $row->quantity,
            ];
            if ($showCost) {
                $fields[] = $row->receipt_unit_cost;
            }

            return $fields;
        });
    }

    private function exportReceipts(iterable $rows): StreamedResponse
    {
        $headers = ['驗收日期', '驗收單號', '收料單號', '採購單號', '供應商', '品號', '子件', '數量', '單位', '倉別', '狀態'];
        $showPrices = Gate::allows('viewPrices', 'receipt');
        if ($showPrices) {
            array_push($headers, '單價 NT$', '未稅金額 NT$');
        }

        return ReportCsv::download('receipt.csv', $headers, $rows, function (ReceiptAcceptanceLine $row) use ($showPrices): array {
            $fields = [
                $row->acceptance->accepted_at->toDateString(), ReportCsv::text($row->acceptance->number),
                ReportCsv::text($row->receiptLine->document->number), ReportCsv::text($row->acceptance->order->number),
                ReportCsv::text($row->acceptance->order->party_name), ReportCsv::text($row->receiptLine->product_sku),
                ReportCsv::text($row->receiptLine->product_name), $row->quantity, ReportCsv::text($row->receiptLine->unit),
                ReportCsv::text($row->warehouse->name), $row->acceptance->reversed_at ? '已沖銷' : '已過帳',
            ];
            if ($showPrices) {
                array_push($fields, $row->unit_price, $row->amount);
            }

            return $fields;
        });
    }

    private static function pendingKind(string $kind): string
    {
        return match ($kind) {
            'gift' => '贈品（預設）',
            'defer' => '另補單',
            default => '正常收料',
        };
    }

    private function exportDocumentLines(iterable $rows): StreamedResponse
    {
        return ReportCsv::download($this->report.'.csv', ['單據日期', '單號', '製令單號', '品號', '子件', '數量', '單位', '倉庫', '申請人'], $rows,
            fn (MaterialDocumentLine $row): array => [
                $row->document->document_date->toDateString(), ReportCsv::text($row->document->number),
                ReportCsv::text($row->document->manufacturingOrder?->number), ReportCsv::text($row->product_sku),
                ReportCsv::text($row->product_name), $row->quantity, ReportCsv::text($row->unit),
                ReportCsv::text($row->warehouse->name), ReportCsv::text($row->document->creator->name),
            ]);
    }
}
