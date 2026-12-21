<?php

namespace App\Services\Academics;

/** Convert score input to hundredths without floating-point arithmetic. */
final class ResultScore
{
    public static function hundredths(mixed $value): ?int
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }
        $decimal = strtr(trim((string) $value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.',
        ]);
        if (! preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,2}))?$/D', $decimal, $parts)) {
            return null;
        }

        return 100 * (int) $parts[1] + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function display(int $value): string
    {
        $whole = (string) intdiv($value, 100);
        $fraction = $value % 100;

        return $fraction === 0 ? $whole : $whole.'.'.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
    }
}
