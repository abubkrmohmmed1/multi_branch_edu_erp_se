<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExamRounds
{
    public function __construct(private Enrollment $enrollment, private ResultScope $scope, private SupervisorScope $supervision) {}

    /** May open the results area at all. What they can do there depends on the branch workflow below. */
    public function canManage(object $actor): bool
    {
        return $this->hasExamAccess($actor) || $this->isExamOffice($actor, (int) $actor->branch_id);
    }

    private function hasExamAccess(object $actor): bool
    {
        return in_array($actor->role, ['super_admin', 'branch_director', 'academic_supervisor', 'exam_office'], true)
            && ($actor->branch_id !== null || $actor->role === 'super_admin')
            && in_array('exams.manage', PermissionCatalog::permissionsForRole($actor->role), true);
    }

    private function isExamOffice(object $actor, int $branch): bool
    {
        return $actor->role === 'exam_office' && $actor->branch_id !== null && (int) $actor->branch_id === $branch
            && in_array(SupervisorScope::PUBLISH, PermissionCatalog::permissionsForRole($actor->role), true)
            && $this->supervision->enforced($branch);
    }

    /** Create rounds, change the plan and publish. Once enforced, only the branch exam office. */
    private function canPlan(object $actor, int $branch): bool
    {
        if (! $this->supervision->enforced($branch)) {
            return $this->hasExamAccess($actor);
        }

        return $this->isExamOffice($actor, $branch);
    }

    /** Approve or return one section's sheets. Once enforced, only a supervisor assigned to it. */
    public function canReview(object $actor, int $branch, int $section): bool
    {
        if (! $this->hasExamAccess($actor)) {
            return false;
        }
        if (! $this->supervision->enforced($branch)) {
            return true;
        }

        return $actor->role === 'academic_supervisor' && in_array($section, $this->supervision->sectionIds($actor), true);
    }

    /** @return list<int>|null null means every section of the branch */
    private function visibleSections(object $actor, int $branch): ?array
    {
        return $actor->role === 'academic_supervisor' && $this->supervision->enforced($branch)
            ? $this->supervision->sectionIds($actor) : null;
    }

    public function authorize(object $actor, int $branch): void
    {
        abort_unless($this->hasExamAccess($actor) || $this->isExamOffice($actor, $branch), 403);
        $this->scope->assertBranch($actor, $branch);
    }

    public function authorizeSection(object $actor, int $branch, int $section): void
    {
        $this->authorize($actor, $branch);
        $visible = $this->visibleSections($actor, $branch);
        abort_unless($visible === null || in_array($section, $visible, true), 403);
    }

    private function years(int $branch): Builder
    {
        return DB::table('academic_branch_years as y')->join('academic_years as a', 'a.id', '=', 'y.year_id')
            ->where('y.branch_id', $branch)->where('y.state', '!=', 'draft');
    }

    private function rounds(int $year): Builder
    {
        return DB::table('academic_exam_rounds as r')->join('academic_periods as p', 'p.id', '=', 'r.period_id')->where('p.branch_year_id', $year);
    }

    private function choices(int $year): Builder
    {
        return $this->scope->pairs()->where(['y.id' => $year, 's.archived' => false, 'g.is_active' => true]);
    }

    private function plan(int $round): Builder
    {
        return DB::table('academic_exam_round_subjects as plan')->where('plan.round_id', $round);
    }

    private function scopeKey(object $item): string
    {
        return $item->section_id.':'.$item->grade_subject_id;
    }

    public function index(Request $request, object $actor): array
    {
        abort_unless($this->canManage($actor), 403);
        $data = $request->validate(['branch' => 'nullable|integer|min:1', 'year' => 'nullable|integer|min:1', 'round' => 'nullable|integer|min:1', 'section' => 'nullable|integer|min:1']);
        $branches = DB::table('branches')->when($actor->branch_id !== null, fn ($q) => $q->where('id', $actor->branch_id))->orderBy('id')->get(['id', 'name']);
        $branch = (int) ($data['branch'] ?? $branches->first()?->id ?? 0);
        $this->authorize($actor, $branch);
        abort_unless($branches->contains('id', $branch), 404);
        $years = $this->years($branch)->orderByRaw("case when y.state = 'active' then 0 else 1 end")->orderByDesc('y.starts_on')->get(['y.id', 'y.state', 'a.name', 'y.starts_on', 'y.ends_on']);
        $year = isset($data['year']) ? ($years->firstWhere('id', (int) $data['year']) ?? abort(404)) : $years->first();
        $enforced = $this->supervision->enforced($branch);
        $visible = $this->visibleSections($actor, $branch);
        $canPlan = $this->canPlan($actor, $branch);
        $scoped = $visible !== null;
        $periods = $year ? DB::table('academic_periods')->where('branch_year_id', $year->id)->orderBy('starts_on')->get() : collect();
        $rounds = $year ? $this->rounds((int) $year->id)->orderByDesc('r.starts_on')->orderBy('r.name')->get(['r.*', 'p.name as period']) : collect();
        $round = isset($data['round']) ? ($rounds->firstWhere('id', (int) $data['round']) ?? abort(404)) : $rounds->first();
        $sections = $year ? DB::table('academic_sections as s')->join('grade_levels as g', fn ($j) => $j->on('g.id', '=', 's.grade_id')->where('g.branch_id', $branch))
            ->where('s.branch_year_id', $year->id)->when($visible !== null, fn ($q) => $q->whereIn('s.id', $visible))
            ->orderBy('g.sort_order')->orderBy('s.name')->get(['s.id', 's.name', 'g.name as grade']) : collect();
        $section = isset($data['section']) ? ($sections->firstWhere('id', (int) $data['section']) ?? abort(404)) : null;
        $assessments = $round ? DB::table('academic_result_assessments as a')->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('grade_levels as g', 'g.id', '=', 's.grade_id')->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'a.grade_subject_id')->on('gs.grade_id', '=', 'g.id')->on('gs.branch_year_id', '=', 's.branch_year_id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')->where(['a.round_id' => $round->id, 's.branch_year_id' => $year->id])
            ->when($section, fn ($q) => $q->where('s.id', $section->id))->when($visible !== null, fn ($q) => $q->whereIn('s.id', $visible))->orderBy('g.sort_order')->orderBy('s.name')->orderBy('m.name')
            ->paginate(40, ['a.id', 'a.title', 'a.state', 'a.assessed_on', 'a.section_id', 'a.grade_subject_id', 'g.name as grade', 's.name as section', 'm.name as subject'])->withQueryString() : null;
        $canCreate = $canPlan && $year?->state === 'active' && DB::table('academic_active_years')->where(['branch_id' => $branch, 'branch_year_id' => $year->id])->exists();

        $choices = $canCreate ? $this->choices((int) $year->id)->orderBy('g.sort_order')->orderBy('s.name')->orderBy('m.name')
            ->get(['s.id as section_id', 'gs.id as grade_subject_id', 's.name as section', 'g.name as grade', 'm.name as subject'])
            ->map(fn ($item) => (array) $item + ['key' => $this->scopeKey($item)]) : collect();
        $planned = $round ? $this->plan((int) $round->id)->when($visible !== null, fn ($q) => $q->whereIn('plan.section_id', $visible))->leftJoin('academic_result_assessments as a', fn ($j) => $j->on('a.round_id', '=', 'plan.round_id')->on('a.section_id', '=', 'plan.section_id')->on('a.grade_subject_id', '=', 'plan.grade_subject_id'))
            ->join('academic_sections as s', 's.id', '=', 'plan.section_id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->join('academic_grade_subjects as gs', 'gs.id', '=', 'plan.grade_subject_id')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->orderBy('g.sort_order')->orderBy('s.name')->orderBy('m.name')->get(['plan.section_id', 'plan.grade_subject_id', 's.name as section', 'g.name as grade', 'm.name as subject', 'a.state', 'a.id as assessment_id'])
            ->map(fn ($item) => (array) $item + ['key' => $this->scopeKey($item)]) : collect();
        $totalPlanned = $planned->count();
        $approved = $planned->where('state', 'approved')->count();
        $pending = $planned->filter(fn ($item) => $item['state'] !== 'approved' && $item['state'] !== 'published')->values();
        $problems = [];
        if ($enforced && $canCreate) {
            $open = $round !== null && $round->published_at === null;
            $problems = $this->supervision->roundProblems((int) $year->id, $branch, $open ? $planned->pluck('section_id')->map(fn ($id) => (int) $id)->all() : [], true);
        }
        $blocksPublish = $enforced && $canCreate && $round !== null
            && $this->supervision->roundProblems((int) $year->id, $branch, $planned->pluck('section_id')->map(fn ($id) => (int) $id)->all(), false) !== [];
        $canPublish = $canCreate && $round !== null && $round->published_at === null && $totalPlanned > 0 && $approved === $totalPlanned && ! $blocksPublish;

        return compact('branches', 'branch', 'years', 'year', 'periods', 'rounds', 'round', 'sections', 'section', 'assessments', 'canCreate', 'choices', 'planned', 'totalPlanned', 'approved', 'pending', 'canPublish', 'enforced', 'canPlan', 'scoped', 'problems');
    }

    public function report(object $actor, int $roundId, int $sectionId, PublishedResults $published): array
    {
        abort_unless($this->canManage($actor), 403);
        $round = DB::table('academic_exam_rounds as r')->join('academic_periods as p', 'p.id', '=', 'r.period_id')
            ->join('academic_branch_years as y', 'y.id', '=', 'p.branch_year_id')->join('academic_years as l', 'l.id', '=', 'y.year_id')
            ->join('branches as b', 'b.id', '=', 'y.branch_id')->where('r.id', $roundId)->whereNotNull('r.published_at')
            ->first(['r.*', 'y.branch_id', 'y.id as branch_year_id', 'l.name as school_year', 'b.name as branch', 'p.name as period']) ?? abort(404);
        $this->authorizeSection($actor, (int) $round->branch_id, $sectionId);
        $section = $this->enrollment->section((int) $round->branch_id, $sectionId);
        abort_unless((int) $section->branch_year_id === (int) $round->branch_year_id && $this->plan($roundId)->where('plan.section_id', $sectionId)->exists(), 404);
        $students = $published->forSection($roundId, $sectionId)->groupBy('student_id')->map(fn ($rows) => [
            'name' => $rows->first()->full_name, 'academic_code' => $rows->first()->academic_code,
            'results' => $rows->map(fn ($row) => ['subject' => $row->subject, 'max_score' => $row->max_score, 'score' => $row->score, 'status' => $row->status])->values(),
        ])->values();

        return compact('round', 'section', 'students');
    }

    /** Read-only class list for one planned section. No guardian or contact data. */
    public function students(object $actor, int $roundId, int $sectionId): array
    {
        abort_unless($this->canManage($actor), 403);
        $round = DB::table('academic_exam_rounds as r')->join('academic_periods as p', 'p.id', '=', 'r.period_id')
            ->join('academic_branch_years as y', 'y.id', '=', 'p.branch_year_id')->where('r.id', $roundId)
            ->first(['r.id', 'r.name', 'y.branch_id', 'y.id as branch_year_id']) ?? abort(404);
        $this->authorizeSection($actor, (int) $round->branch_id, $sectionId);
        abort_unless($this->plan($roundId)->where('plan.section_id', $sectionId)->exists(), 404);
        $section = DB::table('academic_sections as s')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where('s.id', $sectionId)->first(['s.id', 's.name', 'g.name as grade']);
        $subjects = $this->plan($roundId)->join('academic_grade_subjects as gs', 'gs.id', '=', 'plan.grade_subject_id')
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')->where('plan.section_id', $sectionId)->orderBy('m.name')->pluck('m.name');
        $students = DB::table('academic_placements as p')->join('academic_enrollments as e', 'e.id', '=', 'p.enrollment_id')
            ->join('students as st', 'st.id', '=', 'e.student_id')->where(['p.section_id' => $sectionId, 'p.state' => 'current'])
            ->orderBy('st.full_name')->orderBy('st.id')->get(['st.full_name', 'st.academic_code']);

        return compact('round', 'section', 'subjects', 'students');
    }

    public function create(Request $request, object $actor): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor): array {
            abort_unless($this->canManage($actor), 403);
            $data = $request->validate(['period_id' => 'required|integer|min:1', 'name' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on']);
            $plan = $request->validate(['subjects' => 'required|array|max:500', 'subjects.*' => ['required', 'distinct:strict', 'regex:/^[1-9][0-9]{0,9}:[1-9][0-9]{0,9}$/D']])['subjects'];
            $period = DB::table('academic_periods as p')->join('academic_branch_years as y', 'y.id', '=', 'p.branch_year_id')
                ->join('branches as b', 'b.id', '=', 'y.branch_id')->join('academic_active_years as a', fn ($j) => $j->on('a.branch_id', '=', 'b.id')->on('a.branch_year_id', '=', 'y.id'))
                ->where(['p.id' => $data['period_id'], 'b.is_active' => true, 'y.state' => 'active'])->first(['p.*', 'y.branch_id', 'y.starts_on as year_start', 'y.ends_on as year_end']) ?? abort(404);
            $this->authorize($actor, (int) $period->branch_id);
            abort_unless($this->canPlan($actor, (int) $period->branch_id), 403);
            if ($data['starts_on'] < max($period->starts_on, $period->year_start) || $data['ends_on'] > min($period->ends_on, $period->year_end)) {
                throw ValidationException::withMessages(['starts_on' => 'بداية الدورة ونهايتها لازم تكون داخل الفترة الدراسية.']);
            }
            if (DB::table('academic_exam_rounds')->where(['period_id' => $period->id, 'name' => $data['name']])->exists()) {
                throw ValidationException::withMessages(['name' => 'في دورة بنفس الاسم في الفترة الدراسية دي.']);
            }
            $round = DB::table('academic_exam_rounds')->insertGetId($data + ['created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->writePlan($round, (int) $period->branch_year_id, $plan);
            $this->assertCoversBranch($round, (int) $period->branch_year_id, (int) $period->branch_id, true);
            AuditLogger::logAction($request, 'academic_exam_round_created', 'academic_exam_round', $round, ['period_id' => (int) $period->id, 'subjects' => count($plan)], (int) $period->branch_id);

            return ['round' => $round, 'branch' => (int) $period->branch_id, 'year' => (int) $period->branch_year_id];
        });
    }

    private function writePlan(int $round, int $year, array $submitted): void
    {
        $allowed = $this->choices($year)->get(['s.id as section_id', 'gs.id as grade_subject_id'])->keyBy(fn ($item) => $this->scopeKey($item));
        $current = $this->plan($round)->get()->keyBy(fn ($item) => $this->scopeKey($item));
        $recorded = DB::table('academic_result_assessments')->where('round_id', $round)->get(['section_id', 'grade_subject_id'])->keyBy(fn ($item) => $this->scopeKey($item));
        if ($recorded->keys()->diff($submitted)->isNotEmpty() || collect($submitted)->diff($allowed->keys()->merge($current->keys()))->isNotEmpty()) {
            throw ValidationException::withMessages(['subjects' => 'اختار مواد من فصول السنة دي، وما ممكن تشيل مادة بدأ فيها الرصد.']);
        }
        foreach ($current->except($submitted) as $old) {
            $this->plan($round)->where('plan.id', $old->id)->delete();
        }
        foreach (collect($submitted)->diff($current->keys()) as $key) {
            $item = $allowed[$key];
            DB::table('academic_exam_round_subjects')->insert(['round_id' => $round, 'section_id' => $item->section_id, 'grade_subject_id' => $item->grade_subject_id]);
        }
    }

    private function writableRound(object $actor, int $round): object
    {
        abort_unless($this->canManage($actor), 403);
        $ctx = DB::table('academic_exam_rounds as r')->join('academic_periods as p', 'p.id', '=', 'r.period_id')
            ->join('academic_branch_years as y', 'y.id', '=', 'p.branch_year_id')
            ->join('academic_active_years as active', fn ($j) => $j->on('active.branch_year_id', '=', 'y.id')->on('active.branch_id', '=', 'y.branch_id'))
            ->join('branches as b', 'b.id', '=', 'y.branch_id')->where(['r.id' => $round, 'y.state' => 'active', 'b.is_active' => true])
            ->first(['r.*', 'y.branch_id', 'y.id as branch_year_id']) ?? abort(404);
        $this->authorize($actor, (int) $ctx->branch_id);
        abort_unless($this->canPlan($actor, (int) $ctx->branch_id), 403);
        abort_unless($ctx->published_at === null, 409, 'الدورة دي اتنشرت ومقفولة.');

        return $ctx;
    }

    public function updatePlan(Request $request, object $actor, int $round): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $round): array {
            $ctx = $this->writableRound($actor, $round);
            $data = $request->validate(['revision' => 'required|integer|min:0', 'subjects' => 'required|array|max:500', 'subjects.*' => ['required', 'distinct:strict', 'regex:/^[1-9][0-9]{0,9}:[1-9][0-9]{0,9}$/D']]);
            $this->assertRoundRevision($ctx, (int) $data['revision']);
            $this->writePlan($round, (int) $ctx->branch_year_id, $data['subjects']);
            $this->assertCoversBranch($round, (int) $ctx->branch_year_id, (int) $ctx->branch_id, true);
            DB::table('academic_exam_rounds')->where('id', $round)->update(['revision' => (int) $ctx->revision + 1, 'updated_at' => now()]);
            AuditLogger::logAction($request, 'academic_exam_round_plan_updated', 'academic_exam_round', $round, ['subjects' => count($data['subjects'])], (int) $ctx->branch_id);

            return ['round' => $round, 'branch' => (int) $ctx->branch_id, 'year' => (int) $ctx->branch_year_id];
        });
    }

    private function assertCoversBranch(int $round, int $year, int $branch, bool $needSupervisors): void
    {
        if (! $this->supervision->enforced($branch)) {
            return;
        }
        $planned = $this->plan($round)->pluck('plan.section_id')->map(fn ($id) => (int) $id)->all();
        if (($problems = $this->supervision->roundProblems($year, $branch, $planned, $needSupervisors)) !== []) {
            throw ValidationException::withMessages(['subjects' => $problems]);
        }
    }

    private function assertRoundRevision(object $ctx, int $revision): void
    {
        if ((int) $ctx->revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'خطة الدورة اتحدّثت. افتح الدورة تاني قبل الحفظ أو النشر.']);
        }
    }

    public function publish(Request $request, object $actor, int $round): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $round): array {
            $ctx = $this->writableRound($actor, $round);
            $data = $request->validate(['revision' => 'required|integer|min:0', 'confirm' => 'required|accepted']);
            $this->assertRoundRevision($ctx, (int) $data['revision']);
            $this->assertCoversBranch($round, (int) $ctx->branch_year_id, (int) $ctx->branch_id, false);
            $expected = $this->plan($round)->get(['section_id', 'grade_subject_id'])->map(fn ($item) => $this->scopeKey($item))->sort()->values()->all();
            $allSheets = DB::table('academic_result_assessments')->where('round_id', $round)->get(['id', 'section_id', 'grade_subject_id', 'state']);
            if ($expected === [] || $allSheets->contains(fn ($a) => $a->state !== 'approved')
                || $expected !== $allSheets->map(fn ($a) => $this->scopeKey($a))->sort()->values()->all()) {
                throw ValidationException::withMessages(['publish' => 'اعتمد كل كشوف المواد المخطط ليها قبل نشر الدورة كاملة.']);
            }
            $now = now();
            DB::table('academic_result_assessments')->where('round_id', $round)->update(['state' => 'published', 'published_at' => $now, 'revision' => DB::raw('revision + 1'), 'updated_at' => $now]);
            DB::table('academic_exam_rounds')->where('id', $round)->update(['revision' => (int) $ctx->revision + 1, 'published_at' => $now, 'published_by' => $actor->id, 'updated_at' => $now]);
            AuditLogger::logAction($request, 'academic_exam_round_published', 'academic_exam_round', $round, ['subjects' => count($expected)], (int) $ctx->branch_id);

            return ['round' => $round, 'branch' => (int) $ctx->branch_id, 'year' => (int) $ctx->branch_year_id];
        });
    }

}
