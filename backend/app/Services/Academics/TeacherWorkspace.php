<?php

namespace App\Services\Academics;

use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TeacherWorkspace
{
    private function scoped(object $user): Builder
    {
        $today = Enrollment::today();

        return DB::table('academic_teaching_assignments as a')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_active_years as ay', function ($join): void {
                $join->on('ay.branch_year_id', '=', 'y.id')->on('ay.branch_id', '=', 'y.branch_id');
            })
            ->join('academic_years as label', 'label.id', '=', 'y.year_id')
            ->join('branches as b', 'b.id', '=', 'y.branch_id')
            ->join('grade_levels as g', function ($join): void {
                $join->on('g.id', '=', 's.grade_id')->on('g.branch_id', '=', 'y.branch_id');
            })
            ->join('academic_grade_subjects as gs', function ($join): void {
                $join->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 'y.id');
            })
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where('a.employee_id', $user->role === 'teacher' ? ($user->employee_id ?? null) : null)
            ->where('e.branch_id', $user->branch_id)
            ->where(['e.status' => 'active', 'e.role_code' => 'teacher', 's.archived' => false,
                'y.state' => 'active', 'b.is_active' => true, 'g.is_active' => true])
            ->where(fn (Builder $q) => $q->whereColumn('e.branch_id', 'y.branch_id')
                ->orWhereExists(fn (Builder $link) => $link->from('academic_teacher_branches as l')->selectRaw('1')
                    ->whereColumn('l.employee_id', 'e.id')->whereColumn('l.branch_id', 'y.branch_id')))
            ->where('y.starts_on', '<=', $today)->where('y.ends_on', '>=', $today)
            ->where('a.starts_on', '<=', $today)->where('a.ends_before', '>', $today);
    }

    public function pair(object $user, int $section, int $gradeSubject): Builder
    {
        return $this->scoped($user)->where(['s.id' => $section, 'gs.id' => $gradeSubject]);
    }

    public function home(object $user): array
    {
        $sections = $this->scoped($user)->orderBy('b.name')->orderBy('g.sort_order')->orderBy('s.name')->orderBy('m.name')
            ->get(['s.id', 's.name', 'g.name as grade', 'b.name as branch', 'label.name as school_year',
                'gs.id as grade_subject_id', 'm.name as subject'])->groupBy('id')->map(function ($rows): array {
                    $section = $rows->first();

                    return [
                        'id' => (int) $section->id, 'name' => $section->name, 'grade' => $section->grade,
                        'branch' => $section->branch, 'school_year' => $section->school_year,
                        'subjects' => $rows->unique('grade_subject_id')->map(fn ($row) => [
                            'id' => (int) $row->grade_subject_id, 'name' => $row->subject,
                        ])->values()->all(),
                    ];
                })->values()->all();

        $permissions = PermissionCatalog::permissionsForRole($user->role);

        $coverVisible = !empty($user->employee_id) && $user->branch_id !== null && in_array('timetable.manage', $permissions, true)
            && app(CoverOccurrences::class)->eligibleBranch((int) $user->employee_id, (int) $user->branch_id);

        return [
            'overview' => ['section_count' => count($sections), 'subject_assignment_count' => array_sum(array_map(fn ($section) => count($section['subjects']), $sections))],
            'sections' => $sections,
            'attendance_duties' => app(DailyAttendance::class)->mySections($user),
            ...($coverVisible ? ['cover_inbox' => app(TeacherCover::class)->inboxCount($user)] : []),
            'tools' => ['roster' => $sections !== [] && in_array('students.view', $permissions, true)]
                + TeacherTools::visibility($permissions, $sections !== [])
                + ['schedule' => $sections !== [] && in_array('timetable.manage', $permissions, true),
                    'results' => $sections !== [] && in_array('exams.manage', $permissions, true),
                    'learning' => $sections !== [] && in_array('courses.manage', $permissions, true) && (PermissionCatalog::addonFeatures()['courses'] ?? false)],
        ];
    }

    public function roster(object $user, int $section, int $gradeSubject): array
    {
        abort_unless($user->role === 'teacher' && in_array('students.view', PermissionCatalog::permissionsForRole($user->role), true), 403);
        $assignment = $this->pair($user, $section, $gradeSubject);
        $scope = (clone $assignment)->first(['s.name as section', 'g.name as grade', 'm.name as subject', 'b.name as branch', 'y.year_id', 'y.branch_id']);
        abort_unless($scope, 404);
        $today = Enrollment::today();
        $students = DB::table('academic_current_placements as current')
            ->join('academic_placements as placement', 'placement.id', '=', 'current.placement_id')
            ->join('academic_enrollments as enrollment', function ($join): void {
                $join->on('enrollment.id', '=', 'placement.enrollment_id')->on('enrollment.student_id', '=', 'current.student_id');
            })
            ->join('students as student', 'student.id', '=', 'enrollment.student_id')
            ->where(['placement.section_id' => $section, 'placement.state' => 'current', 'enrollment.year_id' => $scope->year_id,
                'student.branch_id' => $scope->branch_id, 'student.status' => 'active'])
            ->where('placement.starts_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('placement.ends_before')->orWhere('placement.ends_before', '>', $today))
            ->whereExists($assignment->selectRaw('1'))
            ->orderBy('student.full_name')->orderBy('student.id')->simplePaginate(30, ['student.full_name', 'student.academic_code']);

        return ['section' => $scope->section, 'grade' => $scope->grade, 'subject' => $scope->subject, 'branch' => $scope->branch, 'students' => $students];
    }
}
