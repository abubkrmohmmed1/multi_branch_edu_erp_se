<?php

namespace App\Services\Portal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class GuardianPortalAccess
{
    public static function constrain(Builder $students, object $user): Builder
    {
        if ($user->role !== 'guardian' || ! $user->guardian_id) {
            return $students->whereRaw('1 = 0');
        }

        return $students->where(function (Builder $q) use ($user) {
            $q->where('students.guardian_id', $user->guardian_id)
                ->orWhereExists(function (Builder $grant) use ($user) {
                    $grant->from('guardian_portal_grants as g')
                        ->join('student_guardian_links as l', function ($join) {
                            $join->on('l.student_id', '=', 'g.student_id')->on('l.guardian_id', '=', 'g.guardian_id');
                        })
                        ->whereColumn('g.student_id', 'students.id')
                        ->where(['g.guardian_id' => $user->guardian_id, 'g.user_id' => $user->id, 'l.verified' => true])
                        ->whereIn('l.relationship', ['father', 'mother']);
                });
        });
    }

    public static function allows(object $user, int $student): bool
    {
        return self::constrain(DB::table('students'), $user)->where('students.id', $student)->exists();
    }
}
