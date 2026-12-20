<?php

namespace App\Services\Admissions;

use Illuminate\Support\Facades\DB;

final class SiblingPresence
{
    public function forSelection(object $guardian, string $role): bool
    {
        return DB::table('student_guardian_links')->where(['guardian_id' => $guardian->id, 'verified' => true, 'relationship' => $role])->exists();
    }

    private function siblings(int $student)
    {
        return DB::table('student_guardian_links as parent')
            ->join('student_guardian_links as sibling', function ($join) {
                $join->on('sibling.guardian_id', '=', 'parent.guardian_id')->on('sibling.relationship', '=', 'parent.relationship');
            })->where('parent.student_id', $student)->where('sibling.student_id', '!=', $student)
            ->where('parent.verified', true)->where('sibling.verified', true)->whereIn('parent.relationship', ['father', 'mother']);
    }

    public function forStudent(int $student): bool
    {
        return $this->siblings($student)->exists();
    }

    public function staffInvoiceSnapshot(int $student): ?string
    {
        $siblings = $this->siblings($student)
            ->join('students as s', 's.id', '=', 'sibling.student_id')
            ->leftJoin('grade_levels as g', fn ($join) => $join->on('g.branch_id', '=', 's.branch_id')->on('g.name', '=', 's.grade_level'))
            ->select('g.stage')->distinct()->orderBy('g.stage')->limit(8)->pluck('g.stage')
            ->map(fn ($label) => is_string($label) ? mb_substr(trim($label), 0, 45) : null);
        return $siblings->isEmpty() ? null : json_encode($siblings->filter()->unique()->values()->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
