<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StaffCredentials
{
    public static function isStaff(object $user): bool
    {
        return ! in_array($user->role, ['student', 'guardian'], true);
    }

    public static function resetRequired(object $user): bool
    {
        return self::isStaff($user) && (bool) $user->must_change_password;
    }

    public static function expired(object $user): bool
    {
        return self::resetRequired($user) && (! $user->staff_invitation_expires_at
            || Carbon::parse($user->staff_invitation_expires_at)->lte(now()));
    }

    public static function invitation(): array
    {
        $code = Str::random(32);
        $expires = now()->addHours(72);

        return [$code, $expires, [
            'password' => Hash::make($code), 'must_change_password' => true,
            'staff_invitation_expires_at' => $expires,
        ]];
    }

    public static function change(object $user, string $current, string $next, ?string $currentTokenHash = null): int
    {
        if (self::expired($user) || ! Hash::check($current, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'كلمة المرور الحالية أو رمز الدعوة غير صالح.']);
        }
        if (Hash::check($next, $user->password)) {
            throw ValidationException::withMessages(['new_password' => 'اختار كلمة مرور جديدة مختلفة.']);
        }

        $newHash = Hash::make($next);

        return DB::transaction(function () use ($user, $newHash, $currentTokenHash): int {
            $version = (int) $user->auth_version + 1;
            $candidate = DB::table('users')->where('id', $user->id)->where('auth_version', $user->auth_version);
            if (self::resetRequired($user)) {
                $candidate->where('staff_invitation_expires_at', '>', now());
            }
            $changed = $candidate->update([
                'password' => $newHash, 'auth_version' => $version, 'must_change_password' => false,
                'staff_invitation_expires_at' => null, 'updated_at' => now(),
            ]);
            if (! $changed) {
                throw ValidationException::withMessages(['current_password' => 'بيانات الدخول اتغيرت. سجّل الدخول من جديد.']);
            }
            $tokens = DB::table('api_tokens')->where('user_id', $user->id)->where('auth_version', '<', $version);
            if ($currentTokenHash) {
                (clone $tokens)->where('token_hash', $currentTokenHash)->update(['auth_version' => $version]);
            }
            $tokens->delete();

            return $version;
        });
    }
}
