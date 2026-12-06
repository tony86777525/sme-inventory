<?php

namespace App\Services;

use App\Models\InventoryDocument;
use App\Models\ManufacturingOrder;
use App\Models\MaterialDocument;
use App\Models\Order;
use App\Models\ReceiptAcceptance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DocumentValues
{
    public const MAX_QUANTITY = '999999999999.999';

    public static function saveNewDocument(Order|InventoryDocument|ReceiptAcceptance|ManufacturingOrder|MaterialDocument $document, string $type): void
    {
        $prefix = match ($type) {
            'purchase' => 'PO',
            'receipt' => 'GR',
            'acceptance' => 'AC',
            'manufacturing' => 'MO',
            'issue' => 'MI',
            'return' => 'MR',
            default => null,
        };

        if ($prefix === null) {
            $document->number = self::number($type);
            $document->save();

            return;
        }

        $time = now();
        while (true) {
            $document->number = $prefix.'-'.$time->format('YmdHis');
            try {
                $document->save();

                return;
            } catch (UniqueConstraintViolationException $exception) {
                if (! $document->newQuery()->where('number', $document->number)->sharedLock()->first(['id'])) {
                    throw $exception;
                }

                $time = $time->addSecond();
            }
        }
    }

    public static function number(string $type): string
    {
        $prefix = match ($type) {
            'opening' => 'OB',
            'adjustment' => 'AD',
            'reversal' => 'RV',
        };

        return $prefix.'-'.Str::ulid();
    }

    public static function quantity(mixed $value, string $field, bool $signed = false, bool $allowZero = false): string
    {
        $quantity = self::decimal($value, $field, 12, 3, $signed);

        if (! $allowZero && bccomp($quantity, '0', 3) === 0) {
            self::fail($field, $signed ? '調整數量不能為零。' : '數量須大於零。');
        }

        return $quantity;
    }

    public static function price(mixed $value, string $field): string
    {
        return self::decimal($value, $field, 11, 4);
    }

    public static function amount(string $quantity, string $unitPrice): string
    {
        return bcadd(bcmul($quantity, $unitPrice, 7), '0.5', 0);
    }

    public static function reason(?string $reason): string
    {
        $reason = trim($reason ?? '');
        Validator::make(
            ['reason' => $reason],
            ['reason' => ['required', 'string', 'max:1000']],
            ['reason.required' => '請填寫原因。', 'reason.max' => '原因最多 1,000 字。'],
        )->validate();

        return $reason;
    }

    public static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function decimal(mixed $value, string $field, int $digits, int $scale, bool $signed = false): string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            self::fail($field, '請輸入有效的數值。');
        }

        $value = trim((string) $value);
        $sign = $signed ? '-?' : '';

        if (! preg_match('/^'.$sign.'(?:[0-9]+(?:\\.[0-9]{1,'.$scale.'})?|\\.[0-9]{1,'.$scale.'})$/D', $value)) {
            self::fail($field, "請輸入最多小數 {$scale} 位的數值。");
        }

        $integer = explode('.', ltrim($value, '-'), 2)[0];

        if (strlen(ltrim($integer, '0')) > $digits) {
            self::fail($field, "整數部分最多 {$digits} 位。");
        }

        return bcadd($value, '0', $scale);
    }
}
