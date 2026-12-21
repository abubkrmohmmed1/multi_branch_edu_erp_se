<?php

namespace App\Services\Academics;

use App\Services\PermissionCatalog;
use App\Services\Portal\GuardianPortalAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Exact academic audience and identity rules shared by classroom posts and homework. */
final class LearningScope
{
    public function __construct(private TeacherWorkspace $workspace) {}

    public function teacher(object $actor, int $section, int $subject): object
    {
        abort_unless($actor->role === 'teacher' && $this->hasPermission('teacher', 'courses.manage'), 403);
        abort_unless(PermissionCatalog::addonFeatures()['courses'] ?? false, 403);

        return $this->workspace->pair($actor, $section, $subject)->first([
            's.id as section_id', 's.name as section', 'gs.id as grade_subject_id', 'm.name as subject', 'y.id as branch_year_id',
            'y.year_id', 'b.id as branch_id', 'b.name as branch', 'g.name as grade', 'label.name as school_year',
        ]) ?? abort(404);
    }

    private function hasPermission(string $role, string $permission): bool
    {
        return in_array($permission, PermissionCatalog::permissionsForRole($role), true);
    }

    public function portalStudent(object $actor, ?int $studentId = null): int
    {
        $features = PermissionCatalog::addonFeatures();
        abort_unless($features['courses'] ?? false, 403);
        if ($actor->role === 'student') {
            abort_unless(($features['student_portal'] ?? false) && $this->hasPermission('student', 'portal.access'), 403);
            abort_unless($actor->student_id !== null && ($studentId === null || $studentId === (int) $actor->student_id), 404);

            return (int) $actor->student_id;
        }
        abort_unless($actor->role === 'guardian' && ($features['guardian_portal'] ?? false) && $this->hasPermission('guardian', 'portal.access'), 403);
        abort_unless($studentId !== null && GuardianPortalAccess::allows($actor, $studentId), 404);

        return $studentId;
    }

    public function placement(int $studentId): ?object
    {
        $today = Enrollment::today();

        return DB::table('academic_current_placements as cp')->join('academic_placements as p', 'p.id', '=', 'cp.placement_id')
            ->join('academic_enrollments as en', fn ($j) => $j->on('en.id', '=', 'p.enrollment_id')->on('en.student_id', '=', 'cp.student_id'))
            ->join('academic_sections as s', 's.id', '=', 'p.section_id')
            ->join('academic_branch_years as by', fn ($j) => $j->on('by.id', '=', 's.branch_year_id')->on('by.year_id', '=', 'en.year_id'))
            ->join('academic_active_years as ay', fn ($j) => $j->on('ay.branch_year_id', '=', 'by.id')->on('ay.branch_id', '=', 'by.branch_id'))
            ->join('branches as b', 'b.id', '=', 'by.branch_id')
            ->join('students as st', fn ($j) => $j->on('st.id', '=', 'en.student_id')->on('st.branch_id', '=', 'by.branch_id'))
            ->join('grade_levels as g', fn ($j) => $j->on('g.id', '=', 's.grade_id')->on('g.branch_id', '=', 'by.branch_id'))
            ->where(['cp.student_id' => $studentId, 'p.state' => 'current', 'st.status' => 'active', 's.archived' => false,
                'by.state' => 'active', 'b.is_active' => true, 'g.is_active' => true])
            ->where('by.starts_on', '<=', $today)->where('by.ends_on', '>=', $today)
            ->where('p.starts_on', '<=', $today)->where(fn (Builder $q) => $q->whereNull('p.ends_before')->orWhere('p.ends_before', '>', $today))
            ->first(['st.id as student_id', 'p.id as placement_id', 'en.id as enrollment_id', 'by.year_id', 'by.id as branch_year_id',
                'b.id as branch_id', 'g.id as grade_id', 's.id as section_id', 's.name as section', 'g.name as grade']);
    }

    public function studentOnly(object $actor): object
    {
        abort_unless($actor->role === 'student', 403);

        return $this->placement($this->portalStudent($actor)) ?? abort(404);
    }

    public function subjects(object $placement): Builder
    {
        return DB::table('academic_grade_subjects as gs')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where(['gs.branch_year_id' => $placement->branch_year_id, 'gs.grade_id' => $placement->grade_id]);
    }
}
