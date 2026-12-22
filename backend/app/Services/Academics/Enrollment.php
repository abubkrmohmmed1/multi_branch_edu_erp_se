<?php

namespace App\Services\Academics;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Enrollment
{
    public static function today(): string
    {
        return now(config('app.school_timezone', 'Africa/Khartoum'))->toDateString();
    }

    /** Serialize workflow writes across application processes, before any related read. */
    public function atomic(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            DB::table('academic_write_guard')->where('id', 1)->update(['revision' => DB::raw('(revision + 1) % 1000000')]);

            return $work();
        }, 3);
    }

    public function fail(string $message): never
    {
        throw ValidationException::withMessages(['academic' => $message]);
    }

    public function branchYear(int $branch, int $id): object
    {
        return DB::table('academic_branch_years')->where(['id' => $id, 'branch_id' => $branch])->first() ?? abort(404);
    }

    public function section(int $branch, int $id): object
    {
        return DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where('s.id', $id)->where('y.branch_id', $branch)
            ->first(['s.*', 'y.branch_id', 'y.year_id', 'y.starts_on', 'y.ends_on', 'y.state as year_state', 'g.name as grade', 'g.is_active as grade_active']) ?? abort(404);
    }

    public function grade(int $branch, int $id): object
    {
        return DB::table('grade_levels')->where(['id' => $id, 'branch_id' => $branch, 'is_active' => true])->first() ?? abort(404);
    }

    public function current(int $student): ?object
    {
        return DB::table('academic_current_placements as c')->join('academic_placements as p', 'p.id', '=', 'c.placement_id')
            ->join('academic_sections as s', 's.id', '=', 'p.section_id')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->where('c.student_id', $student)->first(['p.*', 'y.branch_id', 'y.id as branch_year_id', 'y.year_id', 'y.ends_on as year_end', 's.grade_id']);
    }

    private function currentBranchYear(object $section): bool
    {
        return DB::table('academic_active_years')->where(['branch_id' => $section->branch_id, 'branch_year_id' => $section->branch_year_id])->exists();
    }

    private function usable(object $section, string $date): void
    {
        if ($section->archived || ! $section->grade_active || $section->year_state === 'closed' || $date < $section->starts_on || $date > $section->ends_on) {
            $this->fail('راجع الفصل وتاريخ القيد داخل السنة الدراسية.');
        }
    }

    private function enrollId(int $student, int $year): int
    {
        $criteria = ['student_id' => $student, 'year_id' => $year];

        return (int) (DB::table('academic_enrollments')->where($criteria)->value('id') ?? DB::table('academic_enrollments')->insertGetId($criteria));
    }

    private function end(object $current, string $date): void
    {
        if ($date <= $current->starts_on) {
            $this->fail('تاريخ النقل لازم يكون بعد تاريخ بداية القيد الحالي.');
        }
        DB::table('academic_placements')->where('id', $current->id)->update(['state' => 'ended', 'ends_before' => $date]);
        DB::table('academic_current_placements')->where('placement_id', $current->id)->delete();
    }

    private function setCurrent(int $student, int $placement, object $section): void
    {
        DB::table('academic_current_placements')->insert(['student_id' => $student, 'placement_id' => $placement]);
        DB::table('students')->where('id', $student)->update(['branch_id' => $section->branch_id, 'grade_level' => $section->grade, 'updated_at' => now()]);
        DB::table('users')->where(['student_id' => $student, 'role' => 'student'])
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', '!=', $section->branch_id))->update(['branch_id' => $section->branch_id, 'updated_at' => now()]);
    }

    public function pendingReview(int $branch): Builder
    {
        return DB::table('students as st')->where(['st.branch_id' => $branch, 'st.status' => 'active'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('academic_current_placements as c')->whereColumn('c.student_id', 'st.id'));
    }

    public function place(int $branch, int $student, int $sectionId, string $date, int $actor): void
    {
        $known = DB::table('students')->where(['id' => $student, 'branch_id' => $branch, 'status' => 'active'])->first() ?? abort(404);
        $section = $this->section($branch, $sectionId);
        $this->usable($section, $date);
        if (! $this->currentBranchYear($section) || $date > self::today() || $known->grade_level !== $section->grade || $this->current($student)) {
            $this->fail('اختر فصل الصف الحالي في السنة المفعّلة، وتأكد إن الطالب ما عنده قيد شغّال.');
        }
        $enrollment = $this->enrollId($student, $section->year_id);
        if (DB::table('academic_placements')->where('enrollment_id', $enrollment)->whereIn('state', ['planned', 'ended', 'current'])->exists()) {
            $this->fail('في قيد سابق للطالب في السنة دي. راجع سجل القيد أولاً.');
        }
        $id = DB::table('academic_placements')->insertGetId(['enrollment_id' => $enrollment, 'section_id' => $sectionId, 'starts_on' => $date, 'state' => 'current', 'recorded_by' => $actor]);
        $this->setCurrent($student, $id, $section);
    }

    public function move(int $source, int $target, int $student, int $sectionId, string $date, int $actor): void
    {
        $known = DB::table('students')->where(['id' => $student, 'branch_id' => $source, 'status' => 'active'])->first() ?? abort(404);
        $current = $this->current($student) ?? abort(404);
        abort_unless((int) $current->branch_id === $source, 404);
        $section = $this->section($target, $sectionId);
        $this->usable($section, $date);
        if ((int) $section->year_id !== (int) $current->year_id || (int) $section->id === (int) $current->section_id || $date > self::today() || ! $this->currentBranchYear($section)
            || $known->grade_level !== $section->grade || $date > $this->nextDay($current->year_end)) {
            $this->fail('النقل يكون إلى فصل مختلف من نفس الصف والسنة المفعّلة.');
        }
        $this->end($current, $date);
        $id = DB::table('academic_placements')->insertGetId(['enrollment_id' => $current->enrollment_id, 'section_id' => $sectionId, 'prior_id' => $current->id, 'starts_on' => $date, 'state' => 'current', 'recorded_by' => $actor]);
        $this->setCurrent($student, $id, $section);
    }

    public function plan(int $source, int $target, int $sectionId, array $students, string $mode, int $actor, string $expectedStart): void
    {
        $section = $this->section($target, $sectionId);
        $this->usable($section, $section->starts_on);
        if ($section->year_state !== 'draft' || $section->starts_on !== $expectedStart) {
            $this->fail('الترفيع بيكون لسنة لسه تحت التجهيز.');
        }
        foreach ($students as $id => $expected) {
            $student = DB::table('students')->where(['id' => $id, 'branch_id' => $source, 'status' => 'active'])->first() ?? abort(404);
            $current = $this->current((int) $id);
            $currentYear = $current ? DB::table('academic_years')->where('id', $current->year_id)->value('name') : null;
            $targetYear = DB::table('academic_years')->where('id', $section->year_id)->value('name');
            if (! $current || (int) $current->id !== (int) $expected || (int) $current->branch_id !== $source || $currentYear >= $targetYear || $section->starts_on <= $current->starts_on ||
                ($mode === 'repeat' && $student->grade_level !== $section->grade) || ($mode === 'advance' && $student->grade_level === $section->grade)) {
                $this->fail('البيانات اتغيّرت أو الصف والسنة ما مطابقين للاختيار. عاين الكشف تاني.');
            }
            $enrollment = $this->enrollId((int) $id, $section->year_id);
            if (DB::table('academic_placements')->where('enrollment_id', $enrollment)->whereIn('state', ['planned', 'ended', 'current'])->exists()) {
                $this->fail('في قيد أو ترفيع متجهز بالفعل لأحد الطلاب في السنة دي.');
            }
            DB::table('academic_placements')->insert(['enrollment_id' => $enrollment, 'section_id' => $sectionId, 'prior_id' => $current->id, 'starts_on' => $section->starts_on, 'state' => 'planned', 'recorded_by' => $actor]);
        }
    }

    private function nextDay(string $date): string
    {
        return CarbonImmutable::parse($date)->addDay()->toDateString();
    }

    public function activationStatus(int $branch, ?object $year, bool $hasSection): array
    {
        $today = self::today();
        $reason = match (true) {
            $year === null => 'جهّز السنة الدراسية أول.',
            $year->state !== 'draft' => 'التفعيل متاح للسنة تحت التجهيز فقط.',
            $year->starts_on > $today || $year->ends_on < $today => 'فعّل السنة من تاريخ بدايتها ولحد تاريخ نهايتها، بعد تجهيزها.',
            ! $hasSection => 'جهّز فصل واحد على الأقل قبل تفعيل السنة.',
            default => null,
        };
        $oldId = DB::table('academic_active_years')->where('branch_id', $branch)->value('branch_year_id');
        if ($reason === null && $oldId) {
            $old = $this->branchYear($branch, $oldId);
            if ($year->starts_on <= $old->ends_on) {
                $reason = 'السنة الجديدة ما ممكن تتداخل مع السنة الحالية في نفس الفرع.';
            }
        }

        return ['eligible' => $reason === null, 'reason' => $reason, 'active_year_id' => $oldId];
    }

    public function activate(int $branch, int $id): int
    {
        $year = $this->branchYear($branch, $id);
        $review = $this->activationStatus($branch, $year, DB::table('academic_sections')->where(['branch_year_id' => $id, 'archived' => false])->exists());
        if (! $review['eligible']) {
            $this->fail($review['reason']);
        }
        $oldId = $review['active_year_id'];
        $plans = DB::table('academic_placements as p')->join('academic_enrollments as e', 'e.id', '=', 'p.enrollment_id')
            ->join('academic_sections as s', 's.id', '=', 'p.section_id')->where(['s.branch_year_id' => $id, 'p.state' => 'planned'])
            ->orderBy('p.id')->get(['p.*', 'e.student_id']);
        foreach ($plans as $plan) {
            $section = $this->section($branch, $plan->section_id);
            $this->usable($section, $plan->starts_on);
            $current = $this->current($plan->student_id);
            $prior = DB::table('academic_placements')->where('id', $plan->prior_id)->first();
            $student = DB::table('students')->where(['id' => $plan->student_id, 'status' => 'active'])->first();
            if (! $student || ($current && (int) $current->id !== (int) $plan->prior_id) || (! $current && (! $prior || $prior->state !== 'ended' || $prior->ends_before > $plan->starts_on))) {
                $this->fail('قيد أحد الطلاب اتغيّر بعد الترفيع. راجع القيد المجهز قبل تفعيل السنة.');
            }
            if ($current) {
                $this->end($current, min($this->nextDay($current->year_end), $plan->starts_on));
            }
            DB::table('academic_placements')->where('id', $plan->id)->update(['state' => 'current']);
            $this->setCurrent($plan->student_id, $plan->id, $section);
        }
        if ($oldId) {
            $old = $this->branchYear($branch, $oldId);
            $left = DB::table('academic_current_placements as c')->join('academic_placements as p', 'p.id', '=', 'c.placement_id')
                ->join('academic_sections as s', 's.id', '=', 'p.section_id')->where('s.branch_year_id', $oldId)->get(['p.id', 'p.starts_on']);
            foreach ($left as $current) {
                $this->end($current, $this->nextDay($old->ends_on));
            }
            DB::table('academic_branch_years')->where('id', $oldId)->update(['state' => 'closed']);
        }
        DB::table('academic_active_years')->updateOrInsert(['branch_id' => $branch], ['branch_year_id' => $id]);
        DB::table('academic_branch_years')->where('id', $id)->update(['state' => 'active']);

        return $plans->count();
    }

    public function teacherChoices(int $branch): Builder
    {
        return DB::table('employees as e')->where(['e.status' => 'active', 'e.role_code' => 'teacher'])
            ->where(fn ($q) => $q->where('e.branch_id', $branch)->orWhereExists(fn ($link) => $link->selectRaw('1')->from('academic_teacher_branches as tb')->whereColumn('tb.employee_id', 'e.id')->where('tb.branch_id', $branch)));
    }

    public function assignments(int $sectionId): Builder
    {
        return DB::table('academic_teaching_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->join('academic_grade_subjects as gs', 'gs.id', '=', 'a.grade_subject_id')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where('a.section_id', $sectionId)->orderBy('m.name')->orderByDesc('a.starts_on')
            ->select(['a.*', 'e.full_name', 'm.name as subject'])
            ->selectSub($this->linkedTeacherLogin()->limit(1), 'has_teacher_login');
    }

    private function linkedTeacherLogin(): Builder
    {
        return DB::table('users as u')->selectRaw('1')->whereColumn('u.employee_id', 'e.id')
            ->whereColumn('u.branch_id', 'e.branch_id')->where('u.role', 'teacher');
    }

    public function unlinkedAssignmentCount(int $year, string $today): int
    {
        return DB::table('academic_teaching_assignments as a')->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where(['s.branch_year_id' => $year, 's.archived' => false])->where('a.ends_before', '>', $today)
            ->whereNotExists($this->linkedTeacherLogin())->count();
    }

    /** Exclusive end date means a replacement can start the day the predecessor stops. */
    public function assign(int $branch, int $sectionId, int $subject, int $employee, string $start, string $end, int $actor): void
    {
        $section = $this->section($branch, $sectionId);
        $this->usable($section, $start);
        abort_unless(DB::table('academic_grade_subjects')->where(['id' => $subject, 'branch_year_id' => $section->branch_year_id, 'grade_id' => $section->grade_id])->exists(), 404);
        abort_unless($this->teacherChoices($branch)->where('e.id', $employee)->exists(), 404);
        if ($start >= $end || $end > $this->nextDay($section->ends_on)) {
            $this->fail('تاريخ الإسناد لازم يكون داخل السنة، وتاريخ انتهائه بعد بدايته.');
        }
        $key = ['section_id' => $sectionId, 'grade_subject_id' => $subject, 'employee_id' => $employee];
        if (DB::table('academic_teaching_assignments')->where($key)->where('starts_on', '<', $end)->where('ends_before', '>', $start)->exists()) {
            $this->fail('المعلم عنده إسناد لنفس المادة والفصل في التواريخ دي.');
        }
        DB::table('academic_teaching_assignments')->insert($key + ['starts_on' => $start, 'ends_before' => $end, 'recorded_by' => $actor]);
    }

    public function endAssignment(int $branch, int $sectionId, int $assignment, string $date): void
    {
        $s = $this->section($branch, $sectionId);
        $a = DB::table('academic_teaching_assignments')->where(['id' => $assignment, 'section_id' => $sectionId])->first() ?? abort(404);
        if ($s->year_state === 'closed' || $date <= $a->starts_on || $date >= $a->ends_before || $date < self::today()) {
            $this->fail('اختار تاريخ انتهاء بعد بداية الإسناد وقبل تاريخ نهايته، من اليوم وطالع.');
        }
        if (DB::table('academic_occurrence_overrides as o')->join('academic_timetable_slots as t', 't.id', '=', 'o.slot_id')
            ->where('t.teaching_assignment_id', $assignment)->where('o.lesson_date', '>=', $date)->exists()) {
            $this->fail('في تغطية أو تبديل مؤكد على الإسناد ده بعد التاريخ المختار. راجع طلب التغطية أول.');
        }
        $qualifiedCovers = DB::table('academic_occurrence_overrides as o')->join('academic_cover_requests as r', 'r.id', '=', 'o.request_id')
            ->join('academic_grade_subjects as covered', 'covered.id', '=', 'o.effective_grade_subject_id')
            ->join('academic_grade_subjects as current', fn ($j) => $j->on('current.subject_id', '=', 'covered.subject_id')->where('current.id', $a->grade_subject_id))
            ->where(['r.kind' => 'cover', 'r.branch_year_id' => $s->branch_year_id, 'o.effective_employee_id' => $a->employee_id])
            ->where('o.lesson_date', '>=', $date)->where('o.lesson_date', '<', $a->ends_before)->get(['o.slot_id', 'o.lesson_date']);
        $occurrences = app(CoverOccurrences::class);
        foreach ($qualifiedCovers as $cover) {
            $occurrence = $occurrences->get((int) $cover->slot_id, $cover->lesson_date);
            if (!$occurrences->sameSubject($occurrence)->where('a.employee_id', $a->employee_id)->where('a.id', '!=', $assignment)->exists()) {
                $this->fail('الإسناد ده هو أهلية المعلم لتغطية مؤكدة بعد التاريخ المختار. راجع التغطية أول.');
            }
        }
        DB::table('academic_teaching_assignments')->where('id', $assignment)->update(['ends_before' => $date]);
    }
}
