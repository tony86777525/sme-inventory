<?php

namespace App\Filament\Pages;

use App\Filament\Resources\InventoryDocuments\InventoryDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryDocumentLine;
use App\Models\InventoryMovement;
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
        'shipment' => '出貨明細',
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
        return Gate::allows('viewStockReports');
    }

    public function mount(): void
    {
        Gate::authorize('viewStockReports');
        $report = request()->query('report', 'stock');
        abort_unless(is_string($report) && isset(self::REPORTS[$report]), 404);
        $this->report = $report;
    }

    public function table(Table $table): Table
    {
        Gate::authorize('viewStockReports');

        return $table
            ->query(fn (): Builder => match ($this->report) {
                'stock' => StockBalance::query()->with(['product', 'warehouse']),
                'movements' => InventoryMovement::query()->with([
                    'documentLine.document', 'original.documentLine.document', 'reversal.documentLine.document', 'user', 'warehouse',
                ]),
                default => InventoryDocumentLine::query()
                    ->with(['document.order', 'document.warehouse'])
                    ->whereHas('document', fn (Builder $query) => $query
                        ->where('type', $this->report)->whereIn('status', ['posted', 'reversed'])),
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
                TextColumn::make('product.name')->label('商品')->searchable(),
                TextColumn::make('product.unit')->label('單位'),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('quantity')->label('現有量')->sortable(),
            ];
        }

        if ($this->report === 'movements') {
            return [
                TextColumn::make('posted_at')->label('過帳時間')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('documentLine.product_sku')->label('品號')->searchable(),
                TextColumn::make('documentLine.product_name')->label('商品')->searchable(),
                TextColumn::make('quantity')->label('增減量'),
                TextColumn::make('documentLine.unit')->label('單位'),
                TextColumn::make('warehouse.name')->label('倉別'),
                TextColumn::make('documentLine.document.number')->label('異動單號')->searchable()
                    ->url(fn (InventoryMovement $record): string => InventoryDocumentResource::getUrl('view', [
                        'record' => $record->documentLine->document,
                    ])),
                TextColumn::make('related_document')->label('原單／沖銷單')
                    ->state(fn (InventoryMovement $record): ?string => ($record->original ?? $record->reversal)?->documentLine->document->number)
                    ->url(function (InventoryMovement $record): ?string {
                        $related = $record->original ?? $record->reversal;

                        return $related ? InventoryDocumentResource::getUrl('view', ['record' => $related->documentLine->document]) : null;
                    }),
                TextColumn::make('user.name')->label('過帳人員'),
            ];
        }

        return [
            TextColumn::make('document.document_date')->label('單據日期')->date('Y-m-d'),
            TextColumn::make('document.number')->label('單據號碼')->searchable()
                ->url(fn (InventoryDocumentLine $record): string => InventoryDocumentResource::getUrl('view', ['record' => $record->document])),
            TextColumn::make('document.order.number')->label('來源訂單')->searchable()
                ->url(fn (InventoryDocumentLine $record): ?string => $record->document->order
                    ? OrderResource::getUrl('view', ['record' => $record->document->order])
                    : null),
            TextColumn::make('document.order.party_name')->label('往來對象')->searchable(),
            TextColumn::make('product_sku')->label('品號')->searchable(),
            TextColumn::make('product_name')->label('商品')->searchable(),
            TextColumn::make('quantity')->label('數量'),
            TextColumn::make('unit')->label('單位'),
            TextColumn::make('document.warehouse.name')->label('倉別'),
            TextColumn::make('document.status')->label('狀態')->badge()
                ->formatStateUsing(fn (string $state): string => self::documentStatus($state)),
            TextColumn::make('unit_price')->label('單價 NT$')->visible(fn (): bool => Gate::allows('viewPrices', $this->report)),
            TextColumn::make('amount')->label('未稅金額 NT$')->visible(fn (): bool => Gate::allows('viewPrices', $this->report)),
        ];
    }

    private function filters(): array
    {
        $warehouse = SelectFilter::make('warehouse_id')->label('倉別')
            ->options(fn (): array => Warehouse::options(activeOnly: false))
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $query, int|string $id): Builder => match ($this->report) {
                    'stock', 'movements' => $query->where('warehouse_id', $id),
                    default => $query->whereRelation('document', 'warehouse_id', $id),
                },
            ));

        if ($this->report === 'stock') {
            return [
                $warehouse,
                SelectFilter::make('product_status')->label('商品狀態')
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

        return [
            $warehouse,
            $this->datesFilter('單據日期', 'document_date', 'document'),
            SelectFilter::make('document_status')->label('單據狀態')
                ->options(['posted' => '已過帳', 'reversed' => '已沖銷'])
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $query, string $status): Builder => $query->whereRelation('document', 'status', $status),
                )),
        ];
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
            'stock' => ReportCsv::download('stock.csv', ['品號', '商品', '單位', '倉別', '現有量'], $rows,
                fn (StockBalance $row): array => [
                    ReportCsv::text($row->product->sku), ReportCsv::text($row->product->name),
                    ReportCsv::text($row->product->unit), ReportCsv::text($row->warehouse->name), $row->quantity,
                ]),
            'movements' => ReportCsv::download('movements.csv', ['過帳時間', '品號', '商品', '增減量', '單位', '倉別', '異動單號', '原單／沖銷單', '過帳人員'], $rows,
                fn (InventoryMovement $row): array => [
                    $row->posted_at->format('Y-m-d H:i'), ReportCsv::text($row->documentLine->product_sku),
                    ReportCsv::text($row->documentLine->product_name), $row->quantity, ReportCsv::text($row->documentLine->unit),
                    ReportCsv::text($row->warehouse->name),
                    ReportCsv::text($row->documentLine->document->number),
                    ReportCsv::text(($row->original ?? $row->reversal)?->documentLine->document->number),
                    ReportCsv::text($row->user->name),
                ]),
            default => $this->exportDocumentLines($rows),
        };
    }

    private function exportDocumentLines(iterable $rows): StreamedResponse
    {
        $headers = ['單據日期', '單據號碼', '來源訂單', '往來對象', '品號', '商品', '數量', '單位', '倉別', '狀態'];
        $showPrices = Gate::allows('viewPrices', $this->report);
        if ($showPrices) {
            array_push($headers, '單價 NT$', '未稅金額 NT$');
        }

        return ReportCsv::download($this->report.'.csv', $headers, $rows,
            function (InventoryDocumentLine $row) use ($showPrices): array {
                $document = $row->document;
                $fields = [
                    $document->document_date->format('Y-m-d'), ReportCsv::text($document->number),
                    ReportCsv::text($document->order?->number), ReportCsv::text($document->order?->party_name),
                    ReportCsv::text($row->product_sku), ReportCsv::text($row->product_name), $row->quantity,
                    ReportCsv::text($row->unit), ReportCsv::text($document->warehouse->name), self::documentStatus($document->status),
                ];
                if ($showPrices) {
                    array_push($fields, $row->unit_price, $row->amount);
                }

                return $fields;
            });
    }

    private static function documentStatus(string $status): string
    {
        return $status === 'reversed' ? '已沖銷' : '已過帳';
    }
}
