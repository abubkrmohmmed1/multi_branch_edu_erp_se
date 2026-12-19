<?php

namespace App\Services\Accounting;

/** Keep identifiers as strings: leading zeros carry meaning and are never removed. */
final class BankIdentifiers
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function digits(string $value): string
    {
        return strtr($value, self::DIGITS);
    }

    public static function reference(string $value): string
    {
        return trim(self::digits($value));
    }

    public static function referenceKey(string $value): string
    {
        return strtoupper(self::reference($value));
    }

    /** Fixed column only; normalized keys include existing rows without rewriting receipts or historical evidence. */
    public static function referenceKeySql(): string
    {
        $sql = 'UPPER(TRIM(reference_no))';
        foreach (self::DIGITS as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }

    public static function accountNumber(string $value): ?string
    {
        // Remove spaces used for grouping; reject punctuation rather than deleting it blindly.
        $number = preg_replace('/[ \x{00A0}\x{202F}]+/u', '', self::digits($value));

        return $number !== null && preg_match('/\A[0-9]{1,34}\z/', $number) ? $number : null;
    }

    public static function statementAccountReference(string $value): string
    {
        return self::accountNumber($value) ?? self::reference($value);
    }

    /** Only compare against one chosen, independently registered Bankak account pair. */
    public static function matchesRegisteredBankakAccount(string $observed, string $registeredFull, ?string $registeredAlias): bool
    {
        $full = self::accountNumber($registeredFull);
        $candidate = self::accountNumber($observed);
        if ($full === null || strlen($full) !== 16 || $candidate === null) {
            return false;
        }
        if ($candidate === $full) {
            return true;
        }
        $alias = $registeredAlias === null ? null : self::accountNumber($registeredAlias);
        // This is the verified Bankak layout only. No substring or suffix match and no automatic alias issuance.
        return $alias !== null && $candidate === $alias
            && preg_match('/\A12030([0-9]{7})0001\z/', $full, $parts) === 1
            && $parts[1] === $alias;
    }
}
