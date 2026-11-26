<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AccountPassword implements ValidationRule
{
    public const MIN_LENGTH = 6;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (strlen($value) > 72 || str_contains($value, "\0")) {
            $fail('密碼須為 72 位元組以內，且不可包含空字元。');
        }
    }
}
