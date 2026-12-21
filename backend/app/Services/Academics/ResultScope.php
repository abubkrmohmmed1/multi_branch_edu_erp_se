<?php

namespace App\Services\Academics;

use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The historical assessment scope is independent of a pupil's current branch or section. */
final class ResultScope
{
    public function __construct(private TeacherWorkspace $workspace) {}

    public function pairs(): Builder
    {
        return DB::table('academic_sections as s')
            ->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_years as ay', 'ay.id', '=', 'y.year_id')
            ->join('branches as b', 'b.id', '=', 'y.branch_id')
            ->join('grade_levels as g', fn ($j) => $j->on('g.id', '=', 's.grade_id')->on('g.branch_id', '=', 'y.branch_id'))
            ->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 'y.id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id');
    }

    public function pair(int $section, int $subject): object
    {
        return $this->pairs()->where(['s.id' => $section, 'gs.id' => $subject])->first([
            's.id as section_id', 's.name as section', 's.archived', 'g.id as grade_id', 'g.name as grade', 'g.is_active as grade_active',
            'gs.id as subject_id', 'm.name as subject', 'y.id as branch_year_id', 'y.year_id', 'ay.name as school_year',
            'y.state as year_state', 'y.starts_on', 'y.ends_on', 'b.id as branch_id', 'b.name as branch', 'b.is_active as branch_active',
        ]) ?? abort(404);
    }

    public function rounds(object $pair): Builder
    {
        return DB::table('academic_exam_rounds as r')->join('academic_periods as p', 'p.id', '=', 'r.period_id')
            ->where('p.branch_year_id', $pair->branch_year_id);
    }

    public function teacher(object $actor, int $section, int $subject): object
    {
        abort_unless($actor->role === 'teacher' && in_array('exams.manage', PermissionCatalog::permissionsForRole($actor->role), true), 403);
        abort_unless($this->workspace->pair($actor, $section, $subject)->exists(), 404);

        return $this->pair($section, $subject);
    }

    public function assertBranch(object $actor, int $branch): void
    {
        abort_unless(($actor->role === 'super_admin' && $actor->branch_id === null)
            || ($actor->branch_id !== null && (int) $actor->branch_id === $branch), 404);
    }

    public function writable(object $pair): bool
    {
        return $pair->year_state === 'active' && !$pair->archived && $pair->grade_active && $pair->branch_active
            && Enrollment::today() >= $pair->starts_on && Enrollment::today() <= $pair->ends_on
            && DB::table('academic_active_years')->where(['branch_id' => $pair->branch_id, 'branch_year_id' => $pair->branch_year_id])->exists();
    }

    public function roster(object $pair, string $date): Builder
    {
        return DB::table('academic_placements as p')->join('academic_enrollments as en', 'en.id', '=', 'p.enrollment_id')
            ->join('students as st', 'st.id', '=', 'en.student_id')
            ->where(['p.section_id' => $pair->section_id, 'en.year_id' => $pair->year_id])
            ->whereIn('p.state', ['current', 'ended'])->where('p.starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('p.ends_before')->orWhere('p.ends_before', '>', $date));
    }
}
