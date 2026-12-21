<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DailyAttendance
{
    public function __construct(private Enrollment $enrollment) {}

    public static function date(string $date): CarbonImmutable
    {
        $p = explode('-', $date);
        abort_unless(preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) && checkdate((int) $p[1], (int) $p[2], (int) $p[0]), 404);

        return CarbonImmutable::createFromFormat('!Y-m-d', $date);
    }

    public function canOversee(object $user): bool
    {
        return in_array($user->role, ['super_admin', 'branch_director', 'vice_principal'], true)
            && ($user->role === 'super_admin' || $user->branch_id !== null)
            && in_array('attendance.manage', PermissionCatalog::permissionsForRole($user->role), true);
    }

    private function section(int $section): object
    {
        return DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')->join('branches as b', 'b.id', '=', 'y.branch_id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where('s.id', $section)->first(['s.id as section_id', 's.name as section', 's.archived', 'y.id as branch_year_id', 'y.year_id', 'y.branch_id', 'y.state', 'y.starts_on', 'y.ends_on', 'b.is_active as branch_active', 'b.name as branch', 'g.is_active as grade_active', 'g.name as grade']) ?? abort(404);
    }

    private function manager(object $user, object $ctx): void
    {
        abort_unless($this->canOversee($user), 403);
        abort_unless(($user->role === 'super_admin' && $user->branch_id === null) || (int) $user->branch_id === (int) $ctx->branch_id, 404);
    }

    private function candidates(int $branch): Builder
    {
        return DB::table('users as u')->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')->where('u.branch_id', $branch)
            ->where(fn ($q) => $q->where('u.role', 'academic_supervisor')->orWhere(fn ($t) => $t->where(['u.role' => 'teacher', 'e.status' => 'active', 'e.role_code' => 'teacher'])->whereColumn('e.branch_id', 'u.branch_id')));
    }

    public function options(object $user, int $section): array
    {
        $ctx = $this->section($section);
        $this->manager($user, $ctx);
        $officers = $this->candidates((int) $ctx->branch_id)->orderBy('u.name')->get(['u.id', 'u.name', 'u.role'])
            ->filter(fn ($u) => in_array('attendance.manage', PermissionCatalog::permissionsForRole($u->role), true))->values();
        $duties = DB::table('academic_attendance_duties as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('d.section_id', $section)
            ->orderByDesc('d.ends_before')->get(['d.id', 'd.starts_on', 'd.ends_before', 'u.name']);

        return compact('officers', 'duties');
    }

    public function addDuty(Request $request, object $user, int $section): int
    {
        return $this->enrollment->atomic(function () use ($request, $user, $section): int {
            $ctx = $this->section($section);
            $this->manager($user, $ctx);
            abort_unless($ctx->state !== 'closed' && ! $ctx->archived && $ctx->branch_active && $ctx->grade_active, 403);
            $data = $request->validate(['officer' => 'required|integer|min:1', 'starts_on' => 'required|date_format:Y-m-d', 'ends_before' => 'required|date_format:Y-m-d|after:starts_on']);
            $officer = $this->candidates((int) $ctx->branch_id)->where('u.id', $data['officer'])->first(['u.id', 'u.role']) ?? abort(404);
            abort_unless(in_array('attendance.manage', PermissionCatalog::permissionsForRole($officer->role), true), 403);
            if ($data['starts_on'] < max(Enrollment::today(), $ctx->starts_on) || $data['ends_before'] > self::date($ctx->ends_on)->addDay()->toDateString()
                || DB::table('academic_attendance_duties')->where('section_id', $section)->where('starts_on', '<', $data['ends_before'])->where('ends_before', '>', $data['starts_on'])->whereColumn('starts_on', '<', 'ends_before')->exists()) {
                $this->enrollment->fail('اختار مدة غير متداخلة داخل السنة. ممكن نفس المعلم أو المشرف يكون مكلّف بفصول تانية.');
            }
            $id = DB::table('academic_attendance_duties')->insertGetId(['section_id' => $section, 'user_id' => $officer->id, 'starts_on' => $data['starts_on'], 'ends_before' => $data['ends_before'], 'assigned_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_attendance_duty_assigned', 'academic_attendance_duty', $id, ['section_id' => $section, 'officer_id' => $officer->id, 'starts_on' => $data['starts_on'], 'ends_before' => $data['ends_before']], (int) $ctx->branch_id);

            return $id;
        });
    }

    public function endDuty(Request $request, object $user, int $id): void
    {
        $this->enrollment->atomic(function () use ($request, $user, $id): void {
            $duty = DB::table('academic_attendance_duties')->find($id) ?? abort(404);
            $ctx = $this->section((int) $duty->section_id);
            $this->manager($user, $ctx);
            abort_if($ctx->state === 'closed', 403);
            $end = $request->validate(['ends_before' => 'required|date_format:Y-m-d'])['ends_before'];
            if ($end < max(Enrollment::today(), $duty->starts_on) || $end >= $duty->ends_before) {
                $this->enrollment->fail('اختار أول يوم بدون التكليف من اليوم وطالع وقبل نهاية التكليف الحالية.');
            }
            DB::table('academic_attendance_duties')->where('id', $id)->update(['ends_before' => $end, 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_attendance_duty_ended', 'academic_attendance_duty', $id, ['ends_before' => $end], (int) $ctx->branch_id);
        });
    }

    private function ownDuties(object $user): Builder
    {
        $today = Enrollment::today();
        $eligible = $user->branch_id !== null && in_array($user->role, ['teacher', 'academic_supervisor'], true)
            && in_array('attendance.manage', PermissionCatalog::permissionsForRole($user->role), true)
            && $this->candidates((int) $user->branch_id)->where('u.id', $user->id)->exists();

        return DB::table('academic_attendance_duties as d')->join('academic_sections as s', 's.id', '=', 'd.section_id')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_active_years as active', fn ($j) => $j->on('active.branch_year_id', '=', 'y.id')->on('active.branch_id', '=', 'y.branch_id'))
            ->join('branches as b', 'b.id', '=', 'y.branch_id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where(['d.user_id' => $eligible ? $user->id : null, 'y.branch_id' => $user->branch_id, 'y.state' => 'active', 's.archived' => false, 'b.is_active' => true, 'g.is_active' => true])
            ->where('d.starts_on', '<=', $today)->where('d.ends_before', '>', $today)->where('y.starts_on', '<=', $today)->where('y.ends_on', '>=', $today);
    }

    public function mySections(object $user): array
    {
        return $this->ownDuties($user)->orderBy('g.sort_order')->orderBy('s.name')->get(['s.id', 's.name as section', 'g.name as grade', 'b.name as branch', 'd.starts_on'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'section' => $d->section, 'grade' => $d->grade, 'branch' => $d->branch, 'starts_on' => $d->starts_on, 'today' => Enrollment::today()])->all();
    }

    private function scope(object $user, int $section, string $date): array
    {
        self::date($date);
        $ctx = $this->section($section);
        $oversee = $this->canOversee($user);
        if ($oversee) {
            $this->manager($user, $ctx);
        } else {
            abort_unless($this->ownDuties($user)->where('d.section_id', $section)->where('d.starts_on', '<=', $date)->where('d.ends_before', '>', $date)->exists(), 404);
        }
        abort_unless($ctx->state !== 'draft' && $date >= $ctx->starts_on && $date <= min(Enrollment::today(), $ctx->ends_on), 404);
        $writable = $ctx->state === 'active' && ! $ctx->archived && $ctx->branch_active && $ctx->grade_active && Enrollment::today() <= $ctx->ends_on
            && DB::table('academic_active_years')->where(['branch_id' => $ctx->branch_id, 'branch_year_id' => $ctx->branch_year_id])->exists();

        return [$ctx, $writable];
    }

    private function roster(object $ctx, string $date): Builder
    {
        return DB::table('academic_placements as p')->join('academic_enrollments as en', 'en.id', '=', 'p.enrollment_id')->join('students as st', 'st.id', '=', 'en.student_id')
            ->where(['p.section_id' => $ctx->section_id, 'en.year_id' => $ctx->year_id])->whereIn('p.state', ['current', 'ended'])
            ->where('p.starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('p.ends_before')->orWhere('p.ends_before', '>', $date));
    }

    public function readRoster(object $ctx, string $date): Collection
    {
        return $this->roster($ctx, $date)->leftJoin('attendances as at', fn ($j) => $j->on('at.student_id', '=', 'st.id')->where('at.attendance_date', $date))
            ->orderBy('st.full_name')->orderBy('st.id')->get(['st.id', 'st.full_name', 'st.academic_code', 'at.status', 'at.id as mark_id', 'at.academic_daily_register_id as register_id']);
    }

    public function sheet(object $user, int $section, string $date): array
    {
        [$ctx,$writable] = $this->scope($user, $section, $date);
        $register = DB::table('academic_daily_registers')->where(['section_id' => $section, 'attendance_date' => $date])->first();
        $correctionsOnly = $this->canOversee($user);
        $students = $this->readRoster($ctx, $date)->map(function ($s) use ($register, $correctionsOnly) {
            $s->locked_mark = $s->mark_id !== null && ($s->register_id === null || (int) $s->register_id !== (int) ($register?->id ?? 0));
            $s->editable = (! $correctionsOnly || $s->mark_id !== null) && ! $s->locked_mark;
            unset($s->mark_id,$s->register_id);

            return $s;
        });
        $revision = (int) ($register?->revision ?? 0);

        return compact('ctx', 'writable', 'students', 'date', 'section', 'revision', 'correctionsOnly');
    }

    public function record(Request $request, object $user, int $section, string $date): int
    {
        return $this->enrollment->atomic(function () use ($request, $user, $section, $date): int {
            [$ctx,$writable] = $this->scope($user, $section, $date);
            abort_unless($writable, 403);
            $input = $request->validate(['revision' => 'required|integer|min:0', 'marks' => 'required|array|min:1|max:300',
                'marks.*.student_id' => 'required|integer|min:1|distinct', 'marks.*.status' => ['required', Rule::in(array_keys(AcademicSchedule::STATUSES))]]);
            $criteria = ['section_id' => $section, 'attendance_date' => $date];
            $register = DB::table('academic_daily_registers')->where($criteria)->first();
            if ((int) $input['revision'] !== (int) ($register?->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'الكشف اتعدّل من مستخدم تاني. افتحه من جديد قبل الحفظ.']);
            }
            $ids = array_column($input['marks'], 'student_id');
            $placements = $this->roster($ctx, $date)->whereIn('st.id', $ids)->get(['st.id', 'p.id as placement'])->keyBy('id');
            if ($placements->count() !== count($ids)) {
                $this->enrollment->fail('في طالب ما كان مقيد في الفصل في التاريخ ده. ما اتحفظ أي تغيير.');
            }
            $existing = DB::table('attendances')->where('attendance_date', $date)->whereIn('student_id', $ids)->get()->keyBy('student_id');
            if ($this->canOversee($user) && $existing->count() !== count($ids)) {
                $this->enrollment->fail('الإدارة تراجع وتصحح الحضور المسجل. التحضير أول مرة مسؤولية المعلّم أو المشرف المكلّف.');
            }
            $registerId = $register?->id ?? DB::table('academic_daily_registers')->insertGetId($criteria + ['created_at' => now(), 'updated_at' => now()]);
            $audit = [];
            foreach ($input['marks'] as $mark) {
                $student = (int) $mark['student_id'];
                $old = $existing[$student] ?? null;
                if ($old && (int) $old->academic_daily_register_id !== (int) $registerId) {
                    $this->enrollment->fail('في طالب عنده حضور محفوظ مسبقاً من كشف تاني أو من السجل القديم. ما اتحفظ أي تغيير.');
                }
                if ($old?->status === $mark['status']) {
                    continue;
                }
                $values = ['branch_id' => $ctx->branch_id, 'status' => $mark['status'], 'parent_notified' => false, 'academic_daily_register_id' => $registerId,
                    'academic_placement_id' => $placements[$student]->placement, 'recorded_by' => $user->id, 'updated_at' => now()];
                if ($old) {
                    DB::table('attendances')->where('id', $old->id)->update($values);
                } else {
                    DB::table('attendances')->insert($values + ['student_id' => $student, 'attendance_date' => $date, 'created_at' => now()]);
                }
                $audit[] = ['student_id' => $student, 'from' => $old?->status, 'to' => $mark['status']];
            }
            if ($audit === []) {
                return 0;
            }
            DB::table('academic_daily_registers')->where('id', $registerId)->update(['revision' => (int) $input['revision'] + 1, 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_daily_attendance_saved', 'academic_daily_register', $registerId, ['attendance_date' => $date, 'changes' => $audit], (int) $ctx->branch_id);

            return count($audit);
        });
    }

    public function legacyBlocked(int $student, string $date): bool
    {
        return DB::table('attendances')->where(['student_id' => $student, 'attendance_date' => $date])->whereNotNull('academic_daily_register_id')->exists()
            || DB::table('academic_placements as p')->join('academic_enrollments as en','en.id','=','p.enrollment_id')
                ->join('academic_sections as s','s.id','=','p.section_id')->join('academic_branch_years as y','y.id','=','s.branch_year_id')
                ->join('academic_active_years as active','active.branch_year_id','=','y.id')
                ->where(['en.student_id' => $student, 'y.state' => 'active'])->whereIn('p.state',['current', 'ended'])->where('p.starts_on','<=',$date)
                ->where(fn ($q) => $q->whereNull('p.ends_before')->orWhere('p.ends_before','>',$date))->where('y.starts_on','<=',$date)->where('y.ends_on','>=',$date)->exists();
    }
}
