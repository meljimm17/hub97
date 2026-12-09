<?php

namespace App\Support;

use Closure;

class InputRules
{
    /**
     * Validate a Philippine mobile number (09XXXXXXXXX, +639XXXXXXXXX, or 639XXXXXXXXX).
     */
    public static function phMobile(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $normalized = preg_replace('/[\s\-()]+/', '', trim((string) $value));

            if (! preg_match('/^(09|\+?639)\d{9}$/', (string) $normalized)) {
                $fail('Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567).');
            }
        };
    }

    /**
     * Validate a Gmail address (@gmail.com).
     */
    public static function gmail(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $email = strtolower(trim((string) $value));

            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with($email, '@gmail.com')) {
                $fail('Please enter a valid @gmail.com email address.');
            }
        };
    }
}
