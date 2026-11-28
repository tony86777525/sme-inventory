<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class OperationLogs extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = '操作紀錄';

    protected static string|UnitEnum|null $navigationGroup = '設定';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected string $view = 'filament.pages.operation-logs';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAuditLogs');
    }

    public function table(Table $table): Table
    {
        Gate::authorize('viewAuditLogs');

        return $table->query(AuditLog::query()->with(['user', 'auditable']))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('目前沒有操作紀錄')
            ->columns([
                TextColumn::make('created_at')->label('時間')->dateTime('Y-m-d H:i:s')->sortable(),
                TextColumn::make('user.name')->label('操作者')->searchable(),
                TextColumn::make('action')->label('動作')->searchable()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'order.confirmed' => '確認訂單',
                        'order.quantities_reduced' => '調減訂購量',
                        'order.supplement_created' => '建立採購補單',
                        'order.closed' => '結清訂單',
                        'order.voided' => '作廢訂單',
                        'inventory.posted' => '單據過帳',
                        'inventory.receipt_confirmed' => '確認收料單',
                        'inventory.acceptance_created' => '建立驗收單',
                        'inventory.acceptance_completed' => '確認驗收入庫',
                        'inventory.acceptance_reversed' => '沖銷整張驗收單',
                        'inventory.receipt_returned' => '收料單退回草稿',
                        'inventory.reversed' => '沖銷單據',
                        'inventory.voided' => '作廢庫存單據',
                        'user.created' => '新增帳號',
                        'user.roles_changed' => '調整角色',
                        'user.status_changed' => '調整帳號狀態',
                        default => $state,
                    }),
                TextColumn::make('subject')->label('對象')
                    ->state(fn (AuditLog $record): string => $record->auditable?->number
                        ?? $record->auditable?->name
                        ?? class_basename($record->auditable_type).' #'.$record->auditable_id),
                TextColumn::make('changes')->label('原因與變更')->wrap()
                    ->state(fn (AuditLog $record): string => $record->data
                        ? json_encode($record->data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                        : '—'),
            ]);
    }
}
