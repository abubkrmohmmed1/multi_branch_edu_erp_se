<?php

namespace App\Services\Admissions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentIdentity
{
    /** Called inside the directory lock also used by both admission flows. */
    public static function checked(?string $value, ?int $except = null): ?string
    {
        $key = GuardianDirectory::identity($value);
        if ($key === null) {
            return null;
        }
        if (! preg_match('/\A[A-Z0-9]{6,32}\z/', $key)) {
            throw ValidationException::withMessages(['student_national_id' => 'الرقم الوطني غير صالح. راجع القيمة المدخلة.']);
        }
        $duplicate = DB::table('students')->when($except !== null, fn ($q) => $q->where('id', '!=', $except))
            ->where(fn ($q) => $q->where('national_id_lookup', $key)->orWhere('student_national_id', $key))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['student_national_id' => 'الرقم الوطني للطالب موجود بالفعل. راجع السجل الآخر قبل الحفظ.']);
        }

        return $key;
    }
}
