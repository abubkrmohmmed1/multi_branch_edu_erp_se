<?php

namespace App\Services\Academics;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PublishedResults
{
    /** Pass only student IDs already authorized by the portal's identity rules. */
    public function forStudents(array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return $this->rows($this->published()->whereIn('en.student_id', $studentIds));
    }

    /** Caller must verify the round and section belong to an authorized branch. */
    public function forSection(int $round, int $section): Collection
    {
        return $this->rows($this->published()->join('students as st', 'st.id', '=', 'en.student_id')
            ->where(['r.id' => $round, 's.id' => $section])->orderBy('st.full_name')->orderBy('st.id'), ['st.full_name', 'st.academic_code']);
    }

    private function published(): Builder
    {
        return DB::table('academic_result_marks as rm')
            ->join('academic_result_assessments as a', 'a.id', '=', 'rm.assessment_id')
            ->join('academic_exam_rounds as r', 'r.id', '=', 'a.round_id')
            ->join('academic_periods as p', 'p.id', '=', 'r.period_id')
            ->join('academic_sections as s', fn ($j) => $j->on('s.id', '=', 'a.section_id')->on('s.branch_year_id', '=', 'p.branch_year_id'))
            ->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 's.branch_year_id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->join('academic_branch_years as by', 'by.id', '=', 's.branch_year_id')
            ->join('academic_years as ay', 'ay.id', '=', 'by.year_id')
            ->join('branches as b', 'b.id', '=', 'by.branch_id')
            ->join('academic_enrollments as en', fn ($j) => $j->on('en.id', '=', 'rm.enrollment_id')->on('en.year_id', '=', 'by.year_id'))
            ->where('a.state', 'published')->whereNotNull('a.published_at')->whereNotNull('r.published_at');
    }

    private function rows(Builder $query, array $extra = []): Collection
    {
        return $query->orderByDesc('r.starts_on')->orderByDesc('r.id')->orderBy('m.name')->get([
                'en.student_id', 'r.id as round_id', 'r.name as round', 'p.name as period', 'ay.name as school_year', 'b.name as branch',
                'm.name as subject', 'a.title as exam_title', 'a.assessed_on', 'rm.status', 'a.max_hundredths', 'rm.score_hundredths', ...$extra,
            ])->map(function ($mark) {
                $mark->max_score = ResultScore::display((int) $mark->max_hundredths);
                $mark->score = $mark->score_hundredths === null ? null : ResultScore::display((int) $mark->score_hundredths);
                unset($mark->max_hundredths, $mark->score_hundredths);

                return $mark;
            });
    }
}
