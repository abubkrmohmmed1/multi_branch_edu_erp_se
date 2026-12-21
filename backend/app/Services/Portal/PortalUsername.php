<?php

namespace App\Services\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PortalUsername
{
    public const LOGIN_SUFFIX = '@portal.madar.local';

    public static function isAlias(string $value): bool
    {
        return preg_match('/\A(?:m[0-9]{8}|[a-z]{2,12}[0-9]{4})\z/i', $value) === 1;
    }

    public static function guardianStem(string $name): string
    {
        $name = preg_replace('/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $name) ?? '';
        $words = preg_split('/[^\p{L}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = $words[0] ?? '';
        $simple = strtr($first, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        if (in_array($simple, ['ابو', 'عبد', 'ام'], true) && isset($words[1])) {
            $simple .= strtr($words[1], ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        }
        $common = [
            'احمد' => 'ahmed', 'محمد' => 'mohamed', 'محمود' => 'mahmoud', 'مريم' => 'maryam',
            'فاطمة' => 'fatima', 'امنة' => 'amina', 'اماني' => 'amani', 'عائشة' => 'aisha',
            'سلمي' => 'salma', 'خالد' => 'khalid', 'علي' => 'ali', 'عمر' => 'omar',
            'ابوبكر' => 'abubakr', 'عبدالرحمن' => 'abdelrahman', 'عبدالله' => 'abdallah',
            'عبدالعزيز' => 'abdelaziz', 'زينب' => 'zainab', 'هند' => 'hind', 'حسن' => 'hassan',
            'حسين' => 'hussein', 'مصطفي' => 'mustafa', 'سارة' => 'sara',
        ];
        $stem = $common[$simple] ?? preg_replace('/[^a-z]/', '', Str::lower(Str::ascii($simple)));

        return strlen($stem) >= 2 ? substr($stem, 0, 12) : 'wali';
    }

    /** The caller serializes account creation with the admissions directory lock. */
    public static function guardian(string $name, int $start): ?string
    {
        $stem = self::guardianStem($name);
        $occupied = DB::table('users')->where('email', 'like', $stem.'____'.self::LOGIN_SUFFIX)
            ->pluck('email')->mapWithKeys(fn (string $email) => [strtolower($email) => true]);
        for ($offset = 0; $offset < 9000; $offset++) {
            $username = $stem.(1000 + (($start - 1000 + $offset) % 9000));
            if (! $occupied->has($username.self::LOGIN_SUFFIX)) {
                return $username;
            }
        }

        return null;
    }
}
