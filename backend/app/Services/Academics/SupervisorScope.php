<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use App\Services\StaffRoles;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Which sections a supervisor follows, and whether a branch enforces that limit on official results. */
final class SupervisorScope
{
    public const PUBLISH = 'exams.results_publish';

    public function __construct(private Enrollment $enrollment) {}

    public function enforced(int $branch): bool
    {
        return DB::table('academic_results_workflows')->where('branch_id', $branch)->exists();
    }

    public function canAssign(object $actor): bool
    {
        return ($actor->role === 'super_admin' && $actor->branch_id === null)
            || ($actor->role === 'vice_principal' && $actor->branch_id !== null);
    }

    public function canToggle(object $actor): bool
    {
        return $actor->role === 'super_admin' && $actor->branch_id === null;
    }

    private function authorize(object $actor, int $branch): void
    {
        abort_unless($this->canAssign($actor), 403);
        abort_unless($actor->branch_id === null || (int) $actor->branch_id === $branch, 404);
    }

    /** @return list<int> */
    public function sectionIds(object $actor): array
    {
        return DB::table('academic_supervisor_sections')->where('user_id', $actor->id)
            ->pluck('section_id')->map(fn ($id) => (int) $id)->all();
    }

    private function sections(int $year): Builder
    {
        return DB::table('academic_sections as s')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->where(['s.branch_year_id' => $year, 's.archived' => false, 'g.is_active' => true])
            ->orderBy('g.sort_order')->orderBy('g.name')->orderBy('s.name')->select(['s.id', 's.name', 'g.name as grade']);
    }

    private function supervisors(int $branch): Builder
    {
        $assigned = DB::table('staff_role_assignments')
            ->select('user_id')
            ->where('role_code', 'academic_supervisor')
            ->where('branch_id', $branch)
            ->whereNull('revoked_at');

        return DB::table('users')->where('branch_id', $branch)
            ->where(fn ($q) => $q->where('role', 'academic_supervisor')->orWhereIn('id', $assigned));
    }

    /** Sections of a year that nobody currently able to supervise is assigned to. */
    private function unsupervised(int $year, int $branch): array
    {
        $covered = DB::table('academic_supervisor_sections')->whereIn('user_id', $this->supervisors($branch)->select('id'))
            ->pluck('section_id')->map(fn ($id) => (int) $id)->all();

        return $this->sections($year)->get()->reject(fn ($s) => in_array((int) $s->id, $covered, true))->values()->all();
    }

    private function names(iterable $sections): string
    {
        return collect($sections)->map(fn ($s) => $s->grade.' · '.$s->name)->implode('، ');
    }

    /**
     * Plain reasons why a round cannot start or be published: an enforced round covers every section.
     *
     * @param  list<int>  $planned  section ids in the round plan
     * @return list<string>
     */
    public function roundProblems(int $year, int $branch, array $planned, bool $needSupervisors): array
    {
        $problems = [];
        $all = $this->sections($year)->get();
        if ($needSupervisors && ($missing = $this->unsupervised($year, $branch)) !== []) {
            $problems[] = 'فصول ما عندها مشرف: '.$this->names($missing);
        }
        $withSubjects = DB::table('academic_sections as s')->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.grade_id', '=', 's.grade_id')->on('gs.branch_year_id', '=', 's.branch_year_id'))
            ->where('s.branch_year_id', $year)->pluck('s.id')->map(fn ($id) => (int) $id)->all();
        if (($empty = $all->reject(fn ($s) => in_array((int) $s->id, $withSubjects, true)))->isNotEmpty()) {
            $problems[] = 'فصول ما عندها مواد: '.$this->names($empty);
        }
        $left = $all->filter(fn ($s) => in_array((int) $s->id, $withSubjects, true) && ! in_array((int) $s->id, $planned, true));
        if ($planned !== [] && $left->isNotEmpty()) {
            $problems[] = 'الدورة لازم تشمل كل الفصول. الناقص: '.$this->names($left);
        }

        return $problems;
    }

    private function officeReady(int $branch): bool
    {
        return in_array(self::PUBLISH, PermissionCatalog::permissionsForRole('exam_office'), true)
            && (DB::table('users')->where(['role' => 'exam_office', 'branch_id' => $branch])->exists()
                || in_array('exam_office', app(StaffRoles::class)->roleCodesInBranch($branch), true));
    }

    private function activationProblems(int $branch): array
    {
        $year = (int) DB::table('academic_active_years')->where('branch_id', $branch)->value('branch_year_id');
        if (! $year || $this->sections($year)->doesntExist()) {
            return ['ما في سنة دراسية مفعلة وفيها فصول.'];
        }
        $problems = [];
        if (($missing = $this->unsupervised($year, $branch)) !== []) {
            $problems[] = 'فصول ما عندها مشرف: '.$this->names($missing);
        }
        if (! $this->officeReady($branch)) {
            $problems[] = 'ما في حساب مكتب امتحانات في الفرع بصلاحية نشر النتائج.';
        }
        // التغطية شرط إلزامي: كل دور أساسي لازم يكون ليه شخص مسمّى قبل تشغيل سير النتائج.
        if (($missingRoles = app(StaffRoles::class)->missingCoreRoles($branch)) !== []) {
            $problems[] = 'الأدوار الأساسية ناقصة في الفرع: '.implode('، ', $missingRoles).'. اعيّن شخص مسمّى لكل دور من شاشة الأدوار الإلزامية والإسناد.';
        }

        return $problems;
    }

    public function index(Request $request, object $actor): array
    {
        abort_unless($this->canAssign($actor), 403);
        $data = $request->validate(['branch' => 'nullable|integer|min:1', 'year' => 'nullable|integer|min:1']);
        $branches = DB::table('branches')->where('is_active', true)->when($actor->branch_id !== null, fn ($q) => $q->where('id', $actor->branch_id))->orderBy('id')->get(['id', 'name']);
        $branch = (int) ($data['branch'] ?? $branches->first()?->id ?? 0);
        $this->authorize($actor, $branch);
        abort_unless($branches->contains('id', $branch), 404);
        $years = DB::table('academic_branch_years as y')->join('academic_years as a', 'a.id', '=', 'y.year_id')->where('y.branch_id', $branch)
            ->where('y.state', '!=', 'closed')->orderByRaw("case when y.state = 'active' then 0 else 1 end")->orderByDesc('a.name')->get(['y.id', 'y.state', 'a.name']);
        $year = isset($data['year']) ? ($years->firstWhere('id', (int) $data['year']) ?? abort(404)) : $years->first();
        $supervisors = $this->supervisors($branch)->orderBy('name')->get(['id', 'name']);
        $assigned = $year ? DB::table('academic_supervisor_sections as a')->join('academic_sections as s', 's.id', '=', 'a.section_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')->where(['s.branch_year_id' => $year->id, 'u.role' => 'academic_supervisor', 'u.branch_id' => $branch])
            ->orderBy('u.name')->get(['a.section_id', 'u.id', 'u.name'])->groupBy('section_id') : collect();
        $sections = $year ? $this->sections((int) $year->id)->get()->map(fn ($s) => [
            'id' => (int) $s->id, 'grade' => $s->grade, 'name' => $s->name,
            'supervisors' => ($assigned[$s->id] ?? collect())->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name])->values()->all(),
        ])->all() : [];
        $enforced = $this->enforced($branch);
        $canToggle = $this->canToggle($actor);
        $problems = $this->activationProblems($branch);

        return compact('branches', 'branch', 'years', 'year', 'supervisors', 'sections', 'enforced', 'canToggle', 'problems');
    }

    private function target(object $actor, int $section): object
    {
        $row = DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->where('s.id', $section)->first(['s.id', 's.archived', 'y.id as year', 'y.branch_id', 'y.state']) ?? abort(404);
        $this->authorize($actor, (int) $row->branch_id);
        abort_unless($row->state !== 'closed' && ! $row->archived, 409, 'السنة أو الفصل مقفول للتعديل.');

        return $row;
    }

    /** @return array{branch: int, year: int} */
    public function assign(Request $request, object $actor, int $section): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $section): array {
            $row = $this->target($actor, $section);
            $user = (int) $request->validate(['supervisor' => 'required|integer|min:1'])['supervisor'];
            if (! $this->supervisors((int) $row->branch_id)->where('id', $user)->exists()) {
                throw ValidationException::withMessages(['supervisor' => 'اختار مشرف أكاديمي من نفس الفرع.']);
            }
            if (DB::table('academic_supervisor_sections')->insertOrIgnore(['section_id' => $section, 'user_id' => $user, 'assigned_by' => $actor->id, 'created_at' => now()])) {
                AuditLogger::logAction($request, 'academic_supervisor_section_assigned', 'academic_section', $section, ['supervisor' => $user], (int) $row->branch_id);
            }

            return ['branch' => (int) $row->branch_id, 'year' => (int) $row->year];
        });
    }

    /** @return array{branch: int, year: int} */
    public function remove(Request $request, object $actor, int $section, int $user): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $section, $user): array {
            $row = $this->target($actor, $section);
            abort_unless(DB::table('academic_supervisor_sections')->where(['section_id' => $section, 'user_id' => $user])->delete(), 404);
            AuditLogger::logAction($request, 'academic_supervisor_section_removed', 'academic_section', $section, ['supervisor' => $user], (int) $row->branch_id);

            return ['branch' => (int) $row->branch_id, 'year' => (int) $row->year];
        });
    }

    /** @return array{branch: int} */
    public function toggle(Request $request, object $actor): array
    {
        return $this->enrollment->atomic(function () use ($request, $actor): array {
            abort_unless($this->canToggle($actor), 403);
            $data = $request->validate(['branch' => 'required|integer|min:1', 'enabled' => 'required|boolean', 'confirm' => 'required|accepted']);
            $branch = (int) $data['branch'];
            abort_unless(DB::table('branches')->where(['id' => $branch, 'is_active' => true])->exists(), 404);
            if ($data['enabled']) {
                if (($problems = $this->activationProblems($branch)) !== []) {
                    throw ValidationException::withMessages(['enabled' => $problems]);
                }
                DB::table('academic_results_workflows')->insertOrIgnore(['branch_id' => $branch, 'enabled_by' => $actor->id, 'enabled_at' => now()]);
            } else {
                DB::table('academic_results_workflows')->where('branch_id', $branch)->delete();
            }
            AuditLogger::logAction($request, $data['enabled'] ? 'academic_results_workflow_enabled' : 'academic_results_workflow_disabled', 'branch', $branch, [], $branch);

            return ['branch' => $branch];
        });
    }
}
