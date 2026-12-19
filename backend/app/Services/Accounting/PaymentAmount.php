<?php

namespace App\Services\Accounting;

/** Exact comparison and arithmetic for the DECIMAL(12,2) payment fields. */
final class PaymentAmount
{
    public static function cents(mixed $value): ?int
    {
        if (! is_scalar($value) || is_bool($value)
            || ! preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', (string) $value, $parts)) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public static function positiveRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if ((self::cents($value) ?? 0) <= 0) {
                $fail('أدخل مبلغاً موجباً بمنزلتين عشريتين على الأكثر.');
            }
        };
    }
}
