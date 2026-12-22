<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeacherCover
{
    public const STATES = ['pending' => 'بانتظار رد المعلم', 'awaiting_admin' => 'بانتظار اعتماد المشرف', 'confirmed' => 'مؤكد', 'declined' => 'مرفوض', 'withdrawn' => 'مسحوب', 'cancelled' => 'ملغى', 'superseded' => 'اتقفل بطلب آخر'];

    public function __construct(private Enrollment $enrollment, private CoverOccurrences $dates) {}

    private function source(int $slot, string $day, int $employee): object
    {
        $o = $this->dates->get($slot, $day);
        abort_unless((int) $o->employee_id === $employee && $this->dates->eligibleBranch($employee, (int) $o->branch_id), 404);

        return $o;
    }

    private function checkOpen(object $o): void
    {
        if (!$this->dates->future($o)) {
            $this->enrollment->fail('الطلب لازم يتأكد قبل بداية الحصة.');
        }
        if ($this->dates->override((int) $o->slot_id, $o->date) || DB::table('academic_lesson_sessions')->where(['slot_id' => $o->slot_id, 'lesson_date' => $o->date, 'state' => 'taught'])->exists()) {
            $this->enrollment->fail('الحصة دي اتأكّدت بتغطية أو تبديل قبل كدا، أو اتسجّلت كمقدّمة.');
        }
    }

    private function pairs(object $first, int $to, ?object $second): array
    {
        if (!$this->dates->eligibleBranch($to, (int) $first->branch_id)) {
            $this->enrollment->fail('المعلم ما عنده أهلية للتدريس في الفرع ده.');
        }
        $this->checkOpen($first);
        if ($second === null) {
            if (!$this->dates->canCoverSameSubject($first, $to)) {
                $this->enrollment->fail('التغطية المباشرة لازم تكون مع معلم بيدرّس نفس المادة في الفرع.');
            }
            $pairs = [[$first, $to, (int) $first->grade_subject_id]];
        } else {
            if ((int) $first->section_id !== (int) $second->section_id || (int) $first->slot_id === (int) $second->slot_id) {
                $this->enrollment->fail('التبديل بين حصتين مختلفتين لنفس الفصل.');
            }
            $this->checkOpen($second);
            $pairs = [[$first, $to, (int) $second->grade_subject_id], [$second, (int) $first->employee_id, (int) $first->grade_subject_id]];
        }
        $ignore = $second ? [$first, $second] : [$first];
        foreach ($pairs as [$o, $employee]) {
            if ($this->dates->busy($employee, $o, $ignore)) {
                $this->enrollment->fail('في حصة متداخلة مع أحد المعلمين في التوقيت ده، حتى لو في فرع تاني.');
            }
        }

        return $pairs;
    }

    private function request(int $id): object
    {
        return DB::table('academic_cover_requests as r')->join('academic_branch_years as y', 'y.id', '=', 'r.branch_year_id')
            ->join('employees as f', 'f.id', '=', 'r.from_employee_id')->join('employees as t', 't.id', '=', 'r.to_employee_id')
            ->where('r.id', $id)->first(['r.*', 'y.branch_id', 'f.full_name as from_teacher', 't.full_name as to_teacher']) ?? abort(404);
    }

    private function display(object $r): array
    {
        $first = $this->dates->summary((int) $r->first_slot_id, $r->first_date);
        $second = $r->second_slot_id ? $this->dates->summary((int) $r->second_slot_id, $r->second_date) : null;
        $expired = in_array($r->state, ['pending', 'awaiting_admin'], true)
            && (!$first || !$this->dates->future($first) || ($second && !$this->dates->future($second)));
        if ($r->state === 'confirmed') {
            $recorded = DB::table('academic_cover_lesson_sessions as l')->join('employees as e', 'e.id', '=', 'l.actual_employee_id')
                ->where(['l.request_id' => $r->id, 'l.state' => 'taught'])->get(['l.slot_id', 'l.lesson_date', 'e.full_name'])->keyBy(fn ($l) => $l->slot_id.':'.$l->lesson_date);
            foreach (array_filter([$first, $second]) as $o) {
                $o->actual_teacher = $recorded->get($o->slot_id.':'.$o->date)?->full_name;
            }
        }

        return [
            'id' => (int) $r->id, 'kind' => $r->kind, 'state' => $r->state, 'revision' => (int) $r->revision,
            'from_employee_id' => (int) $r->from_employee_id, 'to_employee_id' => (int) $r->to_employee_id,
            'from_teacher' => $r->from_teacher, 'to_teacher' => $r->to_teacher, 'note' => $r->note,
            'first' => $first, 'second' => $second, 'expired' => $expired, 'resolution_note' => $r->resolution_note,
        ];
    }

    public function canAdmin(object $actor): bool
    {
        return in_array($actor->role, ['super_admin', 'branch_director', 'vice_principal', 'academic_supervisor'], true)
            && ($actor->role === 'super_admin' || $actor->branch_id !== null)
            && in_array('timetable.manage', PermissionCatalog::permissionsForRole($actor->role), true);
    }

    private function staffBranch(object $actor, int $branch): void
    {
        abort_unless($this->canAdmin($actor), 403);
        abort_unless(($actor->role === 'super_admin' && $actor->branch_id === null) || (int) $actor->branch_id === $branch, 404);
    }

    private function listing(Builder $q): array
    {
        return $q->join('employees as f', 'f.id', '=', 'r.from_employee_id')->join('employees as t', 't.id', '=', 'r.to_employee_id')
            ->orderByRaw("case when r.state = 'awaiting_admin' then 0 when r.state = 'pending' then 1 else 2 end")->orderByDesc('r.id')->simplePaginate(20, ['r.*', 'f.full_name as from_teacher', 't.full_name as to_teacher'])
            ->through(fn ($r) => $this->display($r))->withQueryString()->toArray();
    }

    public function home(Request $request, object $actor): array
    {
        $mine = $this->dates->teacher($actor);
        $day = $request->validate(['date' => 'nullable|date_format:Y-m-d'])['date'] ?? Enrollment::today();
        ['slots' => $slots, 'covers' => $covers] = $this->scheduledOccurrences($day, $mine);
        $requests = $this->listing(DB::table('academic_cover_requests as r')->where(fn ($q) => $q->where('r.from_employee_id', $mine)->orWhere('r.to_employee_id', $mine)));
        $today = Enrollment::today();

        return compact('day', 'slots', 'covers', 'requests', 'mine', 'today');
    }

    public function todayForTeacher(object $actor): ?array
    {
        $mine = $this->dates->teachers()->where(['e.id' => $actor->employee_id, 'e.branch_id' => $actor->branch_id, 'u.id' => $actor->id])->value('e.id');
        if (! $mine) {
            return null;
        }
        $day = Enrollment::today();
        ['slots' => $slots, 'covers' => $covers] = $this->scheduledOccurrences($day, $mine);

        return $slots->filter(fn ($slot) => ! $slot->cover)
            ->concat($covers)->sortBy('starts_at')->values()->all();
    }

    private function scheduledOccurrences(string $day, int $mine): array
    {
        $slots = $this->dates->on($day)->where('a.employee_id', $mine)->orderBy('t.starts_at')->get(CoverOccurrences::FIELDS)
            ->filter(fn ($o) => $this->dates->eligibleBranch($mine, (int) $o->branch_id))->values()->map(function ($o) use ($day) {
                $o->date = $day;
                $o->cover = $this->dates->override((int) $o->slot_id, $day);
                $o->requestable = !$o->cover && $this->dates->future($o)
                    && !DB::table('academic_lesson_sessions')->where(['slot_id' => $o->slot_id, 'lesson_date' => $day, 'state' => 'taught'])->exists();

                return $o;
            });
        $covers = $this->dates->on($day)->join('academic_occurrence_overrides as o', fn ($j) => $j->on('o.slot_id', '=', 't.id')->where('o.lesson_date', $day))
            ->join('academic_grade_subjects as og', 'og.id', '=', 'o.effective_grade_subject_id')->join('academic_subjects as om', 'om.id', '=', 'og.subject_id')
            ->where('o.effective_employee_id', $mine)->orderBy('t.starts_at')->get([...CoverOccurrences::FIELDS, 'om.name as effective_subject', 'o.request_id'])
            ->filter(fn ($o) => $this->dates->eligibleBranch($mine, (int) $o->branch_id))->values();
        return compact('slots', 'covers');
    }

    public function inboxCount(object $actor): int
    {
        $clock = now(config('app.school_timezone', 'Africa/Khartoum'))->format('H:i:s');
        $day = Enrollment::today();
        return DB::table('academic_cover_requests as r')->join('academic_timetable_slots as f', 'f.id', '=', 'r.first_slot_id')
            ->leftJoin('academic_timetable_slots as s', 's.id', '=', 'r.second_slot_id')
            ->where(['r.to_employee_id' => $actor->employee_id, 'r.state' => 'pending'])
            ->where(fn ($q) => $q->where('r.first_date', '>', $day)->orWhere(fn ($x) => $x->where('r.first_date', $day)->where('f.starts_at', '>', $clock)))
            ->where(fn ($q) => $q->whereNull('r.second_date')->orWhere('r.second_date', '>', $day)->orWhere(fn ($x) => $x->where('r.second_date', $day)->where('s.starts_at', '>', $clock)))->count();
    }

    public function admin(Request $request, object $actor): array
    {
        abort_unless($this->canAdmin($actor), 403);
        $in = $request->validate(['branch' => 'nullable|integer|min:1']);
        $branches = DB::table('branches')->when($actor->branch_id !== null, fn ($q) => $q->where('id', $actor->branch_id))->orderBy('name')->get(['id', 'name']);
        $branch = (int) ($in['branch'] ?? $branches->first()?->id);
        if ($branch) {
            $this->staffBranch($actor, $branch);
            abort_unless($branches->contains('id', $branch), 404);
        }
        $requests = $this->listing(DB::table('academic_cover_requests as r')->join('academic_branch_years as y', 'y.id', '=', 'r.branch_year_id')->where('y.branch_id', $branch));

        return compact('branches', 'branch', 'requests');
    }

    public function options(Request $request, object $actor, int $slot, string $day): array
    {
        $mine = $this->dates->teacher($actor);
        $first = $this->source($slot, $day, $mine);
        $this->checkOpen($first);
        $first->date = $day;
        $swapDate = $request->validate(['swap_date' => 'nullable|date_format:Y-m-d'])['swap_date'] ?? $day;
        $same = $this->dates->sameSubject($first)->where('a.employee_id', '!=', $mine)->distinct()->pluck('a.employee_id');
        $teachers = $this->dates->teachers()->whereIn('e.id', $same)->orderBy('e.full_name')->get(['e.id', 'e.full_name'])->unique('id')
            ->filter(fn ($e) => $this->dates->eligibleBranch((int) $e->id, (int) $first->branch_id) && !$this->dates->busy((int) $e->id, $first, [$first]))->values();
        $swaps = $this->dates->on($swapDate)->join('employees as swap_teacher', 'swap_teacher.id', '=', 'a.employee_id')
            ->where('a.section_id', $first->section_id)->where('a.employee_id', '!=', $mine)->orderBy('t.starts_at')->get([...CoverOccurrences::FIELDS, 'swap_teacher.full_name as teacher'])
            ->filter(function ($second) use ($first, $swapDate, $mine) {
                $second->date = $swapDate;
                $target = (int) $second->employee_id;
                return $this->dates->eligibleBranch($target, (int) $first->branch_id) && $this->dates->future($second)
                    && !$this->dates->override((int) $second->slot_id, $swapDate)
                    && !DB::table('academic_lesson_sessions')->where(['slot_id' => $second->slot_id, 'lesson_date' => $swapDate, 'state' => 'taught'])->exists()
                    && !$this->dates->busy($target, $first, [$first, $second]) && !$this->dates->busy($mine, $second, [$first, $second]);
            })->values();
        $today = Enrollment::today();

        return compact('first', 'swapDate', 'teachers', 'swaps', 'today');
    }

    public function create(Request $request, object $actor): int
    {
        return $this->enrollment->atomic(function () use ($request, $actor): int {
            $mine = $this->dates->teacher($actor);
            $d = $request->validate(['kind' => 'required|in:cover,swap', 'slot' => 'required|integer|min:1', 'date' => 'required|date_format:Y-m-d',
                'teacher' => 'required_if:kind,cover|nullable|integer|min:1', 'swap_slot' => 'required_if:kind,swap|nullable|integer|min:1',
                'swap_date' => 'required_if:kind,swap|nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:320']);
            $first = $this->source((int) $d['slot'], $d['date'], $mine);
            $second = $d['kind'] === 'swap' ? $this->dates->get((int) $d['swap_slot'], $d['swap_date']) : null;
            $to = (int) ($second?->employee_id ?? $d['teacher']);
            abort_unless($to !== $mine, 422, 'اختار معلم غير نفسك.');
            $this->pairs($first, $to, $second);
            $key = ['first_slot_id' => $first->slot_id, 'first_date' => $first->date];
            if (DB::table('academic_cover_requests')->where($key)->whereIn('state', ['pending', 'awaiting_admin'])->exists()) {
                throw ValidationException::withMessages(['slot' => 'في طلب مفتوح أصلاً للحصة دي.']);
            }
            $id = DB::table('academic_cover_requests')->insertGetId($key + ['kind' => $d['kind'], 'branch_year_id' => $first->branch_year_id, 'from_employee_id' => $mine,
                'to_employee_id' => $to, 'second_slot_id' => $second?->slot_id, 'second_date' => $second?->date, 'note' => $d['note'] ?? null,
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($request, $id, (int) $first->branch_id, 'requested', ['kind' => $d['kind']]);

            return $id;
        });
    }

    private function liveRequest(object $r): array
    {
        $first = $this->source((int) $r->first_slot_id, $r->first_date, (int) $r->from_employee_id);
        $second = $r->second_slot_id ? $this->source((int) $r->second_slot_id, $r->second_date, (int) $r->to_employee_id) : null;
        abort_unless((int) $first->branch_year_id === (int) $r->branch_year_id, 404);

        return [$first, $second];
    }

    public function detail(object $actor, int $id, bool $admin = false): array
    {
        $r = $this->request($id);
        $mine = $admin ? null : $this->dates->teacher($actor);
        if ($admin) {
            $this->staffBranch($actor, (int) $r->branch_id);
        } else {
            abort_unless(in_array($mine, [(int) $r->from_employee_id, (int) $r->to_employee_id], true), 404);
        }
        $data = $this->display($r);
        $future = $data['first'] && $this->dates->future($data['first']) && (!$data['second'] || $this->dates->future($data['second']));
        $supervisor = $admin && $this->canApprove($actor) && $r->kind === 'cover';
        $cancel = $supervisor && $r->state === 'confirmed' && $future
            && !DB::table('academic_cover_lesson_sessions')->where(['request_id' => $id, 'state' => 'taught'])->exists();
        $actions = [
            'accept' => $r->state === 'pending' && $mine === (int) $r->to_employee_id && $future,
            'decline' => $r->state === 'pending' && $mine === (int) $r->to_employee_id,
            'withdraw' => in_array($r->state, ['pending', 'awaiting_admin'], true) && $mine === (int) $r->from_employee_id,
            'approve' => $supervisor && $r->state === 'awaiting_admin' && $future,
            'cancel' => $cancel || $supervisor && $r->state === 'awaiting_admin',
        ];

        return ['cover' => $data, 'actions' => $actions, 'admin' => $admin, 'mine' => $mine];
    }

    private function canApprove(object $actor): bool
    {
        return $this->canAdmin($actor) && in_array($actor->role, ['super_admin', 'academic_supervisor'], true);
    }

    public function decide(Request $request, object $actor, int $id, string $action, bool $admin = false): string
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $id, $action, $admin): string {
            $r = $this->request($id);
            $mine = $admin ? null : $this->dates->teacher($actor);
            if ($admin) {
                $this->staffBranch($actor, (int) $r->branch_id);
            } else {
                abort_unless(in_array($mine, [(int) $r->from_employee_id, (int) $r->to_employee_id], true), 404);
            }
            $revision = $request->validate(['revision' => 'required|integer|min:0'])['revision'];
            if ((int) $revision !== (int) $r->revision) {
                $this->enrollment->fail('الطلب اتحدّث. افتحه من جديد قبل الرد.');
            }
            $payload = [];
            if ($action === 'accept' || $action === 'approve') {
                abort_unless(($action === 'accept' && !$admin && $r->state === 'pending' && $mine === (int) $r->to_employee_id)
                    || ($action === 'approve' && $admin && $this->canApprove($actor) && $r->kind === 'cover' && $r->state === 'awaiting_admin'), 403);
                [$first, $second] = $this->liveRequest($r);
                $pairs = $this->pairs($first, (int) $r->to_employee_id, $second);
                $state = $action === 'accept' && $r->kind === 'cover' ? 'awaiting_admin' : 'confirmed';
                if ($state === 'confirmed') {
                    foreach ($pairs as [$occurrence, $teacher, $subject]) {
                        DB::table('academic_occurrence_overrides')->insert(['request_id' => $id, 'slot_id' => $occurrence->slot_id, 'lesson_date' => $occurrence->date,
                            'effective_employee_id' => $teacher, 'effective_grade_subject_id' => $subject, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $affected = DB::table('academic_cover_requests')->where('id', '!=', $id)->whereIn('state', ['pending', 'awaiting_admin'])
                        ->where(function ($q) use ($pairs): void {
                            foreach ($pairs as [$o]) {
                                $q->orWhere(fn ($x) => $x->where(['first_slot_id' => $o->slot_id, 'first_date' => $o->date]))
                                    ->orWhere(fn ($x) => $x->where(['second_slot_id' => $o->slot_id, 'second_date' => $o->date]));
                            }
                        })->update(['state' => 'superseded', 'revision' => DB::raw('revision + 1'), 'updated_at' => now()]);
                    $payload['superseded_count'] = $affected;
                }
            } elseif ($action === 'decline') {
                abort_unless(!$admin && $r->state === 'pending' && $mine === (int) $r->to_employee_id, 403);
                $state = 'declined';
            } elseif ($action === 'withdraw') {
                abort_unless(!$admin && in_array($r->state, ['pending', 'awaiting_admin'], true) && $mine === (int) $r->from_employee_id, 403);
                $state = 'withdrawn';
            } elseif ($action === 'cancel') {
                abort_unless($admin && $this->canApprove($actor) && $r->kind === 'cover' && in_array($r->state, ['confirmed', 'awaiting_admin'], true), 403);
                $payload['reason'] = $request->validate(['reason' => 'required|string|max:320'])['reason'];
                if ($r->state === 'confirmed') {
                    [$first, $second] = $this->liveRequest($r);
                    if (!$this->dates->future($first) || ($second && !$this->dates->future($second))
                        || DB::table('academic_cover_lesson_sessions')->where(['request_id' => $id, 'state' => 'taught'])->exists()) {
                        $this->enrollment->fail('ما ممكن تلغي التغطية بعد بداية واحدة من الحصص أو تسجيل الدرس كمقدّم.');
                    }
                    foreach (array_filter([$first, $second]) as $o) {
                        if ($this->dates->busy((int) $o->employee_id, $o, [$first, ...($second ? [$second] : [])])) {
                            $this->enrollment->fail('رجوع الجدول الأصلي حيعمل تضارب. عالج الحصص المتداخلة أول.');
                        }
                    }
                    DB::table('academic_occurrence_overrides')->where('request_id', $id)->delete();
                }
                $state = 'cancelled';
            } else {
                abort(404);
            }
            DB::table('academic_cover_requests')->where('id', $id)->update(['state' => $state, 'revision' => (int) $r->revision + 1, 'resolution_note' => $payload['reason'] ?? null, 'updated_at' => now()]);
            $this->audit($request, $id, (int) $r->branch_id, $state, $payload);

            return $state;
        });
    }

    private function audit(Request $request, int $id, int $branch, string $action, array $details = []): void
    {
        AuditLogger::logAction($request, 'academic_cover_'.$action, 'academic_cover_request', $id, $details, $branch);
    }
}
