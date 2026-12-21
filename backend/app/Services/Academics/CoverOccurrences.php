<?php

namespace App\Services\Academics;

use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CoverOccurrences
{
    public const FIELDS = ['t.id as slot_id', 't.weekday', 't.period_number', 't.starts_at', 't.ends_at', 't.room',
        'a.id as teaching_assignment_id', 'a.employee_id', 'a.grade_subject_id', 'a.section_id', 'm.name as subject',
        'gs.subject_id as catalog_subject_id', 's.name as section', 'g.name as grade', 'b.id as branch_id', 'b.name as branch',
        'y.id as branch_year_id', 'y.year_id', 'yr.name as school_year'];

    public function teacher(object $actor): int
    {
        abort_unless($actor->role === 'teacher' && in_array('timetable.manage', PermissionCatalog::permissionsForRole('teacher'), true), 403);
        $id = $this->teachers()->where(['e.id' => $actor->employee_id, 'e.branch_id' => $actor->branch_id, 'u.id' => $actor->id])->value('e.id');
        abort_unless($id, 403);

        return (int) $id;
    }

    public function teachers(): Builder
    {
        return DB::table('employees as e')->join('users as u', fn ($j) => $j->on('u.employee_id', '=', 'e.id')->on('u.branch_id', '=', 'e.branch_id'))
            ->where(['e.status' => 'active', 'e.role_code' => 'teacher', 'u.role' => 'teacher']);
    }

    public function eligibleBranch(int $employee, int $branch): bool
    {
        return $this->teachers()->where('e.id', $employee)->where(fn ($q) => $q->where('e.branch_id', $branch)
            ->orWhereExists(fn ($x) => $x->from('academic_teacher_branches as tb')->selectRaw('1')->whereColumn('tb.employee_id', 'e.id')->where('tb.branch_id', $branch)))->exists();
    }

    private function recurring(): Builder
    {
        return DB::table('academic_timetable_slots as t')->join('academic_teaching_assignments as a', 'a.id', '=', 't.teaching_assignment_id')
            ->join('academic_sections as s', 's.id', '=', 'a.section_id')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_years as yr', 'yr.id', '=', 'y.year_id')->join('branches as b', 'b.id', '=', 'y.branch_id')
            ->join('grade_levels as g', fn ($j) => $j->on('g.id', '=', 's.grade_id')->on('g.branch_id', '=', 'y.branch_id'))
            ->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 'y.id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id');
    }

    public function on(string $date): Builder
    {
        $day = DailyAttendance::date($date);

        return $this->recurring()->join('academic_active_years as ay', fn ($j) => $j->on('ay.branch_year_id', '=', 'y.id')->on('ay.branch_id', '=', 'y.branch_id'))
            ->where('t.weekday', $day->dayOfWeekIso)
            ->where(['s.archived' => false, 'g.is_active' => true, 'b.is_active' => true, 'y.state' => 'active'])
            ->where('y.starts_on', '<=', $date)->where('y.ends_on', '>=', $date)
            ->where('t.starts_on', '<=', $date)->where('t.ends_before', '>', $date)
            ->where('a.starts_on', '<=', $date)->where('a.ends_before', '>', $date);
    }

    public function get(int $slot, string $date): object
    {
        $o = $this->on($date)->where('t.id', $slot)->first(self::FIELDS) ?? abort(404);
        $o->date = $date;

        return $o;
    }

    public function summary(int $slot, string $date): ?object
    {
        $row = $this->recurring()->where('t.id', $slot)->first(self::FIELDS);
        if ($row) {
            $row->date = $date;
        }

        return $row;
    }

    public function future(object $occurrence): bool
    {
        $now = now(config('app.school_timezone', 'Africa/Khartoum'))->format('Y-m-d H:i:s');

        return $occurrence->date.' '.substr($occurrence->starts_at, 0, 5).':00' > $now;
    }

    public function override(int $slot, string $date): ?object
    {
        return DB::table('academic_occurrence_overrides as o')->join('employees as e', 'e.id', '=', 'o.effective_employee_id')
            ->join('academic_grade_subjects as gs', 'gs.id', '=', 'o.effective_grade_subject_id')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where(['o.slot_id' => $slot, 'o.lesson_date' => $date])->first(['o.*', 'e.full_name as teacher', 'm.name as subject']);
    }

    public function canCoverSameSubject(object $o, int $employee): bool
    {
        return $this->sameSubject($o)->where('a.employee_id', $employee)->exists();
    }

    public function sameSubject(object $o): Builder
    {
        return DB::table('academic_teaching_assignments as a')->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 's.branch_year_id'))
            ->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where(['s.branch_year_id' => $o->branch_year_id, 'gs.subject_id' => $o->catalog_subject_id, 's.archived' => false, 'g.is_active' => true])
            ->where('a.starts_on', '<=', $o->date)->where('a.ends_before', '>', $o->date);
    }

    /** Exclusions are the original periods being replaced by this very operation. */
    public function busy(int $employee, object $o, array $exclusions): bool
    {
        $ignored = collect($exclusions)->filter(fn ($x) => $x->date === $o->date)->map(fn ($x) => (int) $x->slot_id)->all();
        $busy = $this->on($o->date)->leftJoin('academic_occurrence_overrides as over', fn ($j) => $j->on('over.slot_id', '=', 't.id')->where('over.lesson_date', $o->date))
            ->whereNotIn('t.id', $ignored)->where('t.starts_at', '<', $o->ends_at)->where('t.ends_at', '>', $o->starts_at)
            ->where(fn ($q) => $q->where('over.effective_employee_id', $employee)->orWhere(fn ($regular) => $regular->whereNull('over.id')->where('a.employee_id', $employee)));

        return $busy->exists();
    }
}
