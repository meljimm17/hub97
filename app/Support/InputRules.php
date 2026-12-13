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

    /**
     * Validate a person's name (letters, spaces, dots, hyphens, apostrophes — no digits).
     */
    public static function personName(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $name = trim((string) $value);

            if ($name === '' || ! preg_match('/^[\p{L}\s.\-\']+$/u', $name) || ! preg_match('/\p{L}/u', $name)) {
                $fail('Enter a valid name using letters only (no numbers or special characters).');
            }
        };
    }

    /**
     * Validate a menu or inventory item label (must contain at least one letter; cannot be numbers/symbols only).
     */
    public static function itemLabel(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $label = trim((string) $value);

            if ($label === '' || ! preg_match('/\p{L}/u', $label)) {
                $fail('Must include letters and cannot be numbers or symbols only.');
            }
        };
    }

    /**
     * Validate a GCash / bank / QR payment reference number (8–40 alphanumeric/hyphen chars, with at least 4 digits).
     */
    public static function paymentReference(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $normalized = preg_replace('/\s+/', '', trim((string) $value));

            if (! preg_match('/^[A-Za-z0-9\-]{8,40}$/', (string) $normalized) || preg_match_all('/\d/', (string) $normalized) < 4) {
                $fail('Enter a valid payment reference number (at least 8 characters, e.g. 13-digit GCash reference).');
            }
        };
    }
}
