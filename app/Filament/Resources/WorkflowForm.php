<?php

namespace App\Filament\Resources;

use App\Models\Product;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class WorkflowForm
{
    public static function decimal(string $name, float $step): TextInput
    {
        // Preserve the submitted decimal string for the workflow's fixed-precision validation.
        return TextInput::make($name)
            ->type('number')
            ->inputMode('decimal')
            ->step($step)
            ->rule('numeric');
    }

    public static function product(bool $activeOnly = true): Select
    {
        $options = fn (?string $search = null): array => Product::query()
            ->when($activeOnly, fn (Builder $query) => $query->where('is_active', true))
            ->when(filled($search), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('sku', "%{$search}%")
                ->orWhereLike('name', "%{$search}%")))
            ->orderBy('sku')
            ->limit(30)
            ->get(['id', 'sku', 'name'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => "{$product->sku} {$product->name}"])
            ->all();

        return Select::make('product_id')
            ->label('品號與品名')
            ->searchable()
            ->preload()
            ->dynamicOptions(false)
            ->options(fn (): array => $options())
            ->getSearchResultsUsing($options)
            ->getOptionLabelUsing(function ($value): ?string {
                $product = Product::query()->find($value, ['id', 'sku', 'name']);

                return $product ? "{$product->sku} {$product->name}" : null;
            });
    }

    public static function dateRange(string $column): Filter
    {
        return Filter::make('document_date_range')
            ->label('單據日期')
            ->schema([
                DatePicker::make('from')->label('起日'),
                DatePicker::make('until')->label('迄日'),
            ])
            ->query(fn (Builder $query, array $data) => $query
                ->when($data['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate($column, '>=', $date))
                ->when($data['until'] ?? null, fn (Builder $query, string $date) => $query->whereDate($column, '<=', $date)));
    }

    public static function productFilter(): Filter
    {
        return Filter::make('product_sku')
            ->label('品號')
            ->schema([TextInput::make('sku')->label('品號')])
            ->query(fn (Builder $query, array $data) => $query->when(
                $data['sku'] ?? null,
                fn (Builder $query, string $sku) => $query->whereHas(
                    'lines',
                    fn (Builder $lines) => $lines->whereLike('product_sku', "%{$sku}%"),
                ),
            ));
    }

    public static function save(Closure $operation, array $rawLines): mixed
    {
        try {
            return $operation();
        } catch (ValidationException $exception) {
            self::notifyError('無法儲存單據', $exception);

            $errors = [];
            $lineKeys = array_keys($rawLines);

            foreach ($exception->errors() as $field => $messages) {
                if (preg_match('/^lines\.([0-9]+)\.(.+)$/', $field, $match)) {
                    $lineKey = $lineKeys[(int) $match[1]] ?? null;
                    $field = $lineKey === null ? 'lines' : "lines.{$lineKey}.{$match[2]}";
                }

                if ($field === 'order') {
                    $field = 'order_id';
                }

                $errors["data.{$field}"] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }

    public static function run(Action $action, string $success, Closure $operation): mixed
    {
        try {
            $result = $operation();
        } catch (ValidationException $exception) {
            self::notifyError('無法完成作業', $exception);
            $action->halt();
        }

        Notification::make()->title($success)->success()->send();

        return $result;
    }

    private static function notifyError(string $title, ValidationException $exception): void
    {
        Notification::make()
            ->title($title)
            ->body(implode('。', array_unique(array_merge(...array_values($exception->errors())))))
            ->danger()
            ->send();
    }
}
