<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AcademicSchedule
{
    public const DAYS = [7 => 'الأحد', 1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت'];

    public const STATUSES = ['present' => 'حاضر', 'absent' => 'غائب', 'late' => 'متأخر', 'excused' => 'بعذر'];

    public function __construct(private Enrollment $enrollment, private TeacherWorkspace $workspace) {}

    private function permissions(object $user): array
    {
        return PermissionCatalog::permissionsForRole($user->role);
    }

    public function canAdmin(object $user): bool
    {
        return ! in_array($user->role, ['teacher', 'student', 'guardian'], true)
            && ($user->branch_id !== null || $user->role === 'super_admin')
            && (in_array('timetable.manage', $this->permissions($user), true) || app(DailyAttendance::class)->canOversee($user));
    }

    private function adminBranch(object $user, int $branch): void
    {
        abort_unless($this->canAdmin($user), 403);
        abort_unless($user->role === 'super_admin' && $user->branch_id === null || (int) $user->branch_id === $branch, 404);
    }

    private function assignments(): Builder
    {
        return DB::table('academic_teaching_assignments as a')
            ->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_years as yr', 'yr.id', '=', 'y.year_id')
            ->join('branches as b', 'b.id', '=', 'y.branch_id')
            ->join('grade_levels as g', fn ($j) => $j->on('g.id', '=', 's.grade_id')->on('g.branch_id', '=', 'y.branch_id'))
            ->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 'y.id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->join('employees as e', 'e.id', '=', 'a.employee_id');
    }

    private function slots(): Builder
    {
        return $this->assignments()->join('academic_timetable_slots as t', 't.teaching_assignment_id', '=', 'a.id');
    }

    private function fields(): array
    {
        return ['t.id', 't.teaching_assignment_id', 't.weekday', 't.period_number', 't.starts_at', 't.ends_at', 't.room', 't.starts_on', 't.ends_before',
            'a.starts_on as assigned_from', 'a.ends_before as assigned_until', 'a.employee_id', 'a.grade_subject_id', 'a.section_id',
            'm.name as subject', 'e.full_name as teacher', 's.name as section', 'g.name as grade', 'b.name as branch',
            'y.id as branch_year_id', 'y.branch_id', 'y.year_id', 'y.state as year_state', 'y.starts_on as year_from', 'y.ends_on as year_until',
            'yr.name as school_year', 's.archived', 'b.is_active as branch_active', 'g.is_active as grade_active'];
    }

    private function activeYear(object $slot): bool
    {
        return $slot->year_state === 'active' && ! $slot->archived && $slot->branch_active && $slot->grade_active
            && DB::table('academic_active_years')->where(['branch_id' => $slot->branch_id, 'branch_year_id' => $slot->branch_year_id])->exists();
    }

    private function nextDay(string $date): string
    {
        return CarbonImmutable::parse($date)->addDay()->toDateString();
    }

    private function hasWeekday(string $start, string $end, int $weekday): bool
    {
        $date = CarbonImmutable::parse($start);

        return $date->addDays(($weekday - $date->dayOfWeekIso + 7) % 7)->toDateString() < $end;
    }

    public function adminHome(Request $request, object $user): array
    {
        abort_unless($this->canAdmin($user), 403);
        $in = $request->validate(['branch' => 'nullable|integer|min:1', 'year' => 'nullable|integer|min:1', 'section' => 'nullable|integer|min:1']);
        $permissions = $this->permissions($user);
        $today = Enrollment::today();
        $branches = DB::table('branches')->where('is_active', true)->when($user->branch_id !== null, fn ($q) => $q->where('id', $user->branch_id))->orderBy('name')->get(['id', 'name']);
        $branch = (int) ($in['branch'] ?? $branches->first()?->id);
        if ($branch) {
            $this->adminBranch($user, $branch);
        }
        abort_if($branch && ! $branches->contains(fn ($b) => (int) $b->id === $branch), 404);
        $years = DB::table('academic_branch_years as y')->join('academic_years as yr', 'yr.id', '=', 'y.year_id')->where('y.branch_id', $branch)->orderByDesc('y.starts_on')->get(['y.*', 'yr.name']);
        $activeId = (int) DB::table('academic_active_years')->where('branch_id', $branch)->value('branch_year_id');
        $year = (int) ($in['year'] ?? ($activeId ?: $years->first()?->id));
        $selectedYear = $years->first(fn ($y) => (int) $y->id === $year);
        abort_if($year && ! $selectedYear, 404);
        $sections = DB::table('academic_sections as s')->join('grade_levels as g', 'g.id', '=', 's.grade_id')->where('s.branch_year_id', $year)
            ->orderBy('g.sort_order')->orderBy('g.name')->orderBy('s.name')->get(['s.id', 's.name', 'g.name as grade', 's.archived']);
        $section = (int) ($in['section'] ?? $sections->first(fn ($s) => ! $s->archived)?->id ?? $sections->first()?->id);
        $selectedSection = $sections->first(fn ($s) => (int) $s->id === $section);
        abort_if($section && ! $selectedSection, 404);
        $canSchedule = in_array('timetable.manage', $permissions, true) && $selectedYear && $selectedYear->state !== 'closed' && $selectedSection && ! $selectedSection->archived;
        $daily = app(DailyAttendance::class);
        $canAttendance = $daily->canOversee($user);
        $dutyOptions = $canAttendance && $selectedSection ? $daily->options($user, $section) : ['officers' => [], 'duties' => []];
        $assignments = $canSchedule ? $this->assignments()->where('s.id', $section)->where('e.status', 'active')->where('a.ends_before', '>', $today)
            ->orderBy('m.name')->orderBy('e.full_name')->get(['a.id', 'a.starts_on', 'a.ends_before', 'm.name as subject', 'e.full_name as teacher']) : collect();
        $slots = $section ? $this->slots()->where('s.id', $section)->orderByRaw('case when t.weekday = 7 then 0 else t.weekday end')
            ->orderBy('t.starts_at')->orderByDesc('t.starts_on')->get($this->fields()) : collect();

        return compact('branches', 'branch', 'years', 'year', 'selectedYear', 'sections', 'section', 'selectedSection', 'assignments', 'slots', 'canSchedule', 'canAttendance', 'dutyOptions', 'today');
    }

    public function addSlot(Request $request, object $user, int $section): int
    {
        abort_unless($this->canAdmin($user) && in_array('timetable.manage', $this->permissions($user), true), 403);

        return $this->enrollment->atomic(function () use ($request, $user, $section): int {
            $target = DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')->join('branches as b', 'b.id', '=', 'y.branch_id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
                ->where('s.id', $section)->first(['y.branch_id', 'y.state', 'y.starts_on', 'y.ends_on', 's.archived', 'b.is_active as branch_active', 'g.is_active as grade_active']) ?? abort(404);
            $this->adminBranch($user, (int) $target->branch_id);
            abort_unless($target->state !== 'closed' && ! $target->archived && $target->branch_active && $target->grade_active, 403);
            $data = $request->validate(['assignment' => 'required|integer|min:1', 'weekday' => 'required|integer|between:1,7', 'period_number' => 'required|integer|between:1,24',
                'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i|after:starts_at', 'room' => 'nullable|string|max:60',
                'starts_on' => 'required|date_format:Y-m-d', 'ends_before' => 'required|date_format:Y-m-d|after:starts_on']);
            $assignment = $this->assignments()->where(['a.id' => $data['assignment'], 's.id' => $section, 'e.status' => 'active', 'e.role_code' => 'teacher'])
                ->where(fn ($q) => $q->whereColumn('e.branch_id', 'y.branch_id')->orWhereExists(fn ($l) => $l->from('academic_teacher_branches as x')->selectRaw('1')->whereColumn('x.employee_id', 'e.id')->whereColumn('x.branch_id', 'y.branch_id')))
                ->first(['a.id', 'a.employee_id', 'a.starts_on', 'a.ends_before']) ?? abort(404);
            if ($data['starts_on'] < max(Enrollment::today(), $target->starts_on, $assignment->starts_on) || $data['ends_before'] > min($assignment->ends_before, $this->nextDay($target->ends_on))
                || ! $this->hasWeekday($data['starts_on'], $data['ends_before'], (int) $data['weekday'])) {
                $this->enrollment->fail('مدة الحصة لازم تقع داخل مدة الإسناد والسنة من اليوم وطالع، وتشمل يوم الحصة مرة على الأقل.');
            }
            $room = $data['room'] ?? null;
            $roomKey = $room === null ? null : mb_strtolower(trim(preg_replace('/\s+/u', ' ', $room)));
            $fromTime = $data['starts_at'].':00';
            $toTime = $data['ends_at'].':00';
            $candidates = $this->slots()->where('t.weekday', $data['weekday'])->where('t.starts_on', '<', $data['ends_before'])->where('t.ends_before', '>', $data['starts_on'])
                ->where('a.starts_on', '<', $data['ends_before'])->where('a.ends_before', '>', $data['starts_on'])->where('y.state', '!=', 'closed')->where(['s.archived' => false, 'b.is_active' => true, 'g.is_active' => true, 'e.status' => 'active'])
                ->where(fn ($q) => $q->where('s.id', $section)->orWhere('a.employee_id', $assignment->employee_id)
                    ->when($roomKey !== null, fn ($q) => $q->orWhere(fn ($r) => $r->where('y.branch_id', $target->branch_id)->where('t.room_key', $roomKey))))
                ->get([...$this->fields(), 't.room_key']);
            foreach ($candidates as $existing) {
                $start = max($data['starts_on'], $existing->starts_on, $existing->assigned_from);
                $end = min($data['ends_before'], $existing->ends_before, $existing->assigned_until);
                if (! $this->hasWeekday($start, $end, (int) $data['weekday'])) {
                    continue;
                }
                $sameTime = substr($existing->starts_at, 0, 5).':00' < $toTime && substr($existing->ends_at, 0, 5).':00' > $fromTime;
                $sameSection = (int) $existing->section_id === $section;
                if ($sameSection && ($sameTime || (int) $existing->period_number === (int) $data['period_number'])) {
                    $this->enrollment->fail('الفصل عنده حصة في الفترة دي.');
                }
                if ($sameTime && (int) $existing->employee_id === (int) $assignment->employee_id) {
                    $this->enrollment->fail('المعلم عنده حصة متداخلة في التوقيت دا.');
                }
                if ($sameTime && $roomKey !== null && $existing->room_key === $roomKey && (int) $existing->branch_id === (int) $target->branch_id) {
                    $this->enrollment->fail('القاعة عندها حصة متداخلة في التوقيت دا.');
                }
            }
            $coverCollision = DB::table('academic_occurrence_overrides as o')->join('academic_timetable_slots as t', 't.id', '=', 'o.slot_id')
                ->where('o.effective_employee_id', $assignment->employee_id)->where('t.weekday', $data['weekday'])
                ->where('o.lesson_date', '>=', $data['starts_on'])->where('o.lesson_date', '<', $data['ends_before'])
                ->where('t.starts_at', '<', $toTime)->where('t.ends_at', '>', $fromTime)->exists();
            if ($coverCollision) {
                $this->enrollment->fail('المعلم عنده تغطية أو تبديل مؤكد في نفس الوقت. راجع طلب التغطية قبل تغيير الجدول.');
            }
            unset($data['assignment']);
            $data['starts_at'] = $fromTime;
            $data['ends_at'] = $toTime;
            $id = DB::table('academic_timetable_slots')->insertGetId($data + ['teaching_assignment_id' => $assignment->id, 'room_key' => $roomKey, 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_slot_created', 'academic_slot', $id, ['section_id' => $section], (int) $target->branch_id);

            return $id;
        });
    }

    public function endSlot(Request $request, object $user, int $id): object
    {
        abort_unless($this->canAdmin($user) && in_array('timetable.manage', $this->permissions($user), true), 403);

        return $this->enrollment->atomic(function () use ($request, $user, $id): object {
            $slot = $this->slots()->where('t.id', $id)->first($this->fields()) ?? abort(404);
            $this->adminBranch($user, (int) $slot->branch_id);
            abort_if($slot->year_state === 'closed', 403);
            $end = $request->validate(['ends_before' => 'required|date_format:Y-m-d'])['ends_before'];
            if ($end < max(Enrollment::today(), $slot->starts_on) || $end >= $slot->ends_before
                || DB::table('academic_occurrence_overrides')->where('slot_id', $id)->where('lesson_date', '>=', $end)->exists()
                || DB::table('academic_lesson_sessions')->where('slot_id', $id)->where('lesson_date', '>=', $end)->exists()) {
                $this->enrollment->fail('اختار تاريخ إيقاف أقرب من النهاية الحالية، من اليوم وطالع، ومن غير ما تلغي حصة فيها درس محفوظ أو تغطية مؤكدة.');
            }
            DB::table('academic_timetable_slots')->where('id', $id)->update(['ends_before' => $end, 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_slot_ended', 'academic_slot', $id, ['ends_before' => $end], (int) $slot->branch_id);

            return $slot;
        });
    }

    public function teacherHome(object $user, int $section, int $subject): array
    {
        $permissions = $this->permissions($user);
        $canLesson = in_array('timetable.manage', $permissions, true);
        abort_unless($user->role === 'teacher' && $canLesson, 403);
        $scope = $this->workspace->pair($user, $section, $subject);
        $pair = (clone $scope)->first(['s.name as section', 'g.name as grade', 'm.name as subject', 'b.name as branch', 'label.name as school_year']);
        abort_unless($pair, 404);
        $today = Enrollment::today();
        $slots = $this->slots()->where(['s.id' => $section, 'a.grade_subject_id' => $subject, 'a.employee_id' => $user->employee_id])
            ->where('a.starts_on', '<=', $today)->where('a.ends_before', '>', $today)
            ->whereColumn('t.starts_on', '<', 't.ends_before')->whereExists($scope->selectRaw('1'))
            ->orderByRaw('case when t.weekday = 7 then 0 else t.weekday end')->orderBy('t.starts_at')->get($this->fields());
        foreach ($slots as $slot) {
            $slot->latest_lesson_date = $this->lastOccurrence($slot, $today);
        }

        return compact('pair', 'slots', 'today', 'canLesson', 'section', 'subject');
    }

    private function lastOccurrence(object $slot, string $today): ?string
    {
        $last = min($today, $slot->year_until, CarbonImmutable::parse(min($slot->ends_before, $slot->assigned_until))->subDay()->toDateString());
        $base = CarbonImmutable::parse($last);
        $day = $base->subDays(($base->dayOfWeekIso - (int) $slot->weekday + 7) % 7)->toDateString();

        return $day >= max($slot->starts_on, $slot->assigned_from, $slot->year_from) ? $day : null;
    }

    private function lesson(object $user, int $id, string $date, int $section, int $subject): object
    {
        abort_unless($user->role === 'teacher' && in_array('timetable.manage', $this->permissions($user), true), 403);
        $slot = $this->slots()->where('t.id', $id)->first($this->fields()) ?? abort(404);
        abort_unless($section === (int) $slot->section_id && $subject === (int) $slot->grade_subject_id
            && (int) $user->employee_id === (int) $slot->employee_id
            && $this->workspace->pair($user, $section, $subject)->where('a.id', $slot->teaching_assignment_id)->exists(), 404);
        $parsed = DailyAttendance::date($date);
        abort_unless($parsed->dayOfWeekIso === (int) $slot->weekday
            && $date >= max($slot->starts_on, $slot->assigned_from, $slot->year_from) && $date < min($slot->ends_before, $slot->assigned_until)
            && $date <= min(Enrollment::today(), $slot->year_until), 404);

        return $slot;
    }

    public function lessonSheet(object $user, int $id, string $date, int $section, int $subject): array
    {
        $slot = $this->lesson($user, $id, $date, $section, $subject);
        $effectiveCover = app(CoverOccurrences::class)->override($id, $date);
        $lesson = $effectiveCover ? null : DB::table('academic_lesson_sessions as lesson')->leftJoin('employees as actual', 'actual.id', '=', 'lesson.actual_employee_id')
            ->where(['slot_id' => $id, 'lesson_date' => $date])->first(['lesson.title', 'lesson.notes', 'lesson.state', 'lesson.revision', 'actual.full_name as actual_teacher']);
        $revision = (int) ($lesson?->revision ?? 0);
        $students = in_array('attendance.manage', $this->permissions($user), true)
            ? app(DailyAttendance::class)->readRoster($slot, $date)->map(fn ($s) => ['full_name' => $s->full_name, 'academic_code' => $s->academic_code, 'status' => $s->status]) : collect();

        return compact('slot', 'date', 'lesson', 'students', 'revision', 'section', 'subject', 'effectiveCover');
    }

    public function recordLesson(Request $request, object $user, int $id, string $date, int $section, int $subject): void
    {
        $this->enrollment->atomic(function () use ($request, $user, $id, $date, $section, $subject): void {
            $slot = $this->lesson($user, $id, $date, $section, $subject);
            abort_unless($this->activeYear($slot), 403);
            abort_if(app(CoverOccurrences::class)->override($id, $date), 409, 'الحصة دي عندها معلم بديل مؤكد. التسجيل من حساب المعلم البديل.');
            $data = $request->validate(['title' => 'required|string|max:160', 'notes' => 'nullable|string|max:1000', 'state' => 'required|in:planned,taught', 'revision' => 'required|integer|min:0']);
            $criteria = ['slot_id' => $id, 'lesson_date' => $date];
            $old = DB::table('academic_lesson_sessions')->where($criteria)->first();
            if ((int) $data['revision'] !== (int) ($old?->revision ?? 0)) {
                $this->enrollment->fail('درس الحصة اتعدّل. افتحه من جديد قبل الحفظ.');
            }
            if ($old?->state === 'taught' && $data['state'] === 'planned') {
                $this->enrollment->fail('ما ممكن ترجع الحصة لمسودة بعد تسجيلها كمقدّمة.');
            }
            $next = ['title' => $data['title'], 'notes' => $data['notes'] ?? null, 'state' => $data['state'],
                'actual_employee_id' => $data['state'] === 'taught' ? ($old?->actual_employee_id ?? $slot->employee_id) : null,
                'recorded_by' => $user->id, 'revision' => (int) $data['revision'] + 1, 'updated_at' => now()];
            if ($old) {
                DB::table('academic_lesson_sessions')->where('id',$old->id)->update($next);
            } else {
                DB::table('academic_lesson_sessions')->insert($criteria + $next + ['created_at' => now()]);
            }
            AuditLogger::logAction($request,'academic_lesson_recorded','academic_slot',$id,['lesson_date' => $date, 'state' => $data['state']],(int) $slot->branch_id);
        });
    }
}
