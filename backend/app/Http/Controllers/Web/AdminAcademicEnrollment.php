<?php

namespace App\Http\Controllers\Web;

use App\Services\Academics\AcademicStages;
use App\Services\Academics\Enrollment;
use App\Services\Admissions\GuardianDirectory;
use App\Services\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

trait AdminAcademicEnrollment
{
    private function academicAccess(object $user): array
    {
        $permissions = PermissionCatalog::permissionsForRole($user->role);
        $global = $user->role === 'super_admin' && $user->branch_id === null && in_array('setup.manage', $permissions, true);
        $settings = $global || $user->branch_id !== null && in_array('setup.manage', $permissions, true);
        $teach = $settings || $user->branch_id !== null && $user->role === 'academic_supervisor' && in_array('courses.manage', $permissions, true);
        $enroll = $settings || $user->branch_id !== null && in_array('students.admit', $permissions, true);

        return ['global' => $global, 'settings' => $settings, 'teach' => $teach, 'enroll' => $enroll];
    }

    private function academicBranch(object $user, array $access, int $branch): void
    {
        abort_unless($access['global'] || (int) $user->branch_id === $branch, 403);
        abort_unless(DB::table('branches')->where(['id' => $branch, 'is_active' => true])->exists(), 404);
    }

    public function academicWorkspace(Request $request, Enrollment $service): View|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $access = $this->academicAccess($user);
        abort_unless($access['settings'] || $access['teach'] || $access['enroll'], 403);
        $chosenBranch = null;
        if ($access['global']) {
            $in = $request->validate(['branch_id' => 'nullable|integer|min:1']);
            $chosenBranch = (int) ($in['branch_id'] ?? ($request->has('branch_id') ? 0 : $request->session()->get(self::SESSION_BRANCH_KEY)));
            if (! isset($in['branch_id']) && ! DB::table('branches')->where(['id' => $chosenBranch, 'is_active' => true])->exists()) {
                $request->session()->forget(self::SESSION_BRANCH_KEY);

                return view('admin.academic-choose-branch', $this->viewData($request, $user, 'academic_enrollment', [
                    'academicBranches' => DB::table('branches')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
                ]));
            }
        }

        return view('admin.academic-enrollment', $this->viewData($request, $user, 'academic_enrollment', $this->academicData($request, $service, $user, $chosenBranch, true)));
    }

    public function academicApiWorkspace(Request $request, Enrollment $service): JsonResponse
    {
        $user = $request->attributes->get('authenticated_user_record') ?? abort(401);
        $access = $this->academicAccess($user);
        abort_unless($access['settings'] || $access['teach'], 403);
        $request->validate(['tab' => 'nullable|in:setup,teaching', 'branch_id' => 'nullable|integer|min:1',
            'year' => 'nullable|integer|min:1', 'section' => 'nullable|integer|min:1']);
        $data = $this->academicData($request, $service, $user);
        // Do not put the web roster, students, or session previews on the setup API.
        return response()->json(array_intersect_key($data, array_flip(['access', 'branches', 'branch', 'years', 'year', 'yearId', 'activeId',
            'sectionId', 'sections', 'periods', 'grades', 'stages', 'plansCount', 'subjects', 'teachers', 'otherTeachers', 'assignments', 'reviewState', 'today'])))
            ->header('Cache-Control', 'private, no-store');
    }

    private function academicData(Request $request, Enrollment $service, object $user, ?int $chosenBranch = null, bool $web = false): array
    {
        $access = $this->academicAccess($user);
        abort_unless($access['settings'] || $access['teach'] || $access['enroll'], 403);
        $branches = DB::table('branches')->where('is_active', true)->when(! $access['global'], fn ($q) => $q->where('id', $user->branch_id))->orderBy('id')->get(['id', 'name']);
        $branch = $access['global'] ? ($chosenBranch ?? (int) ($request->input('branch_id') ?: $branches->first()?->id)) : (int) $user->branch_id;
        if ($request->filled('branch_id')) {
            $this->academicBranch($user, $access, (int) $request->input('branch_id'));
        }
        abort_if($branch === 0, 404);
        $years = DB::table('academic_branch_years as y')->join('academic_years as g', 'g.id', '=', 'y.year_id')->where('y.branch_id', $branch)
            ->orderByDesc('g.name')->get(['y.*', 'g.name']);
        $activeId = (int) DB::table('academic_active_years')->where('branch_id', $branch)->value('branch_year_id');
        $year = $request->filled('year') ? $years->firstWhere('id', (int) $request->input('year')) : ($years->firstWhere('id', $activeId) ?? $years->first());
        abort_if($request->filled('year') && ! $year, 404);
        $yearId = (int) ($year->id ?? 0);
        $sections = DB::table('academic_sections as s')->join('grade_levels as g', 'g.id', '=', 's.grade_id')->where('s.branch_year_id', $yearId)
            ->orderBy('g.sort_order')->orderBy('g.name')->orderBy('s.name')->get(['s.*', 'g.name as grade', 'g.stage as grade_stage', 'g.academic_stage_id']);
        $section = $request->filled('section') ? $sections->firstWhere('id', (int) $request->input('section'))
            : ($web && in_array($request->input('tab'), ['roster', 'teaching'], true) ? null : ($sections->firstWhere('archived', 0) ?? $sections->first()));
        abort_if($request->filled('section') && ! $section, 404);
        $sectionId = (int) ($section->id ?? 0);
        $tab = $request->input('tab', 'setup');
        abort_unless(in_array($tab, ['setup', 'roster', 'teaching'], true), 404);
        abort_if($tab === 'roster' && ! $access['enroll'] || $tab === 'teaching' && ! $access['teach'], 403);

        $periods = DB::table('academic_periods')->where('branch_year_id', $yearId)->orderBy('starts_on')->get();
        $grades = DB::table('grade_levels')->where(['branch_id' => $branch, 'is_active' => true])->orderBy('sort_order')->get(['id', 'name', 'stage', 'academic_stage_id']);
        $stages = DB::table('academic_stages')->orderBy('name')->get();
        $labels = $access['settings'] ? DB::table('academic_years')->orderByDesc('name')->pluck('name') : collect();
        $review = $section && $tab === 'roster' && $yearId === $activeId
            ? $service->pendingReview($branch)->where('st.grade_level', $section->grade)->orderBy('st.full_name')->orderBy('st.id')->simplePaginate(20, ['st.id', 'st.full_name', 'st.academic_code'], 'review')->withQueryString() : null;
        $roster = $section && $tab === 'roster' ? DB::table('academic_placements as p')->join('academic_enrollments as e', 'e.id', '=', 'p.enrollment_id')
            ->join('students as st', 'st.id', '=', 'e.student_id')->where('p.section_id', $sectionId)->where('p.state', '!=', 'cancelled')
            ->orderByRaw("case when p.state = 'current' then 0 when p.state = 'planned' then 1 else 2 end")->orderBy('st.full_name')->orderBy('p.id')
            ->simplePaginate(20, ['p.*', 'st.id as student_id', 'st.full_name', 'st.academic_code'], 'roster')->withQueryString() : null;
        $plansCount = $year ? DB::table('academic_placements as p')->join('academic_sections as s', 's.id', '=', 'p.section_id')
            ->where(['s.branch_year_id' => $yearId, 'p.state' => 'planned'])->count() : 0;
        $targets = $tab === 'roster' && $section && $year ? DB::table('academic_sections as s')->join('academic_branch_years as by', 'by.id', '=', 's.branch_year_id')
            ->join('academic_years as y', 'y.id', '=', 'by.year_id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')->join('branches as b', 'b.id', '=', 'by.branch_id')
            ->where(['s.archived' => false, 'g.is_active' => true, 'b.is_active' => true])->where('s.id', '!=', $sectionId)->whereIn('by.state', ['draft', 'active'])
            ->when(! $access['global'], fn ($q) => $q->where('by.branch_id', $branch))->orderBy('y.name')->orderBy('b.name')->orderBy('g.sort_order')->orderBy('s.name')
            ->get(['s.id', 's.name', 'g.name as grade', 'b.name as branch', 'by.branch_id', 'y.name as year', 'by.state']) : collect();
        $subjects = $tab === 'teaching' && $section ? DB::table('academic_grade_subjects as gs')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where(['gs.branch_year_id' => $yearId, 'gs.grade_id' => $section->grade_id])->orderBy('m.name')->get(['gs.id', 'm.name']) : collect();
        $catalog = $tab === 'teaching' ? DB::table('academic_subjects')->orderBy('name')->pluck('name') : collect();
        $teachers = $tab === 'teaching' ? $service->teacherChoices($branch)->orderBy('e.full_name')->get(['e.id', 'e.full_name', 'e.employee_code']) : collect();
        $otherTeachers = $tab === 'teaching' && $access['global'] ? DB::table('employees as e')->join('branches as b', 'b.id', '=', 'e.branch_id')
            ->where(['e.status' => 'active', 'e.role_code' => 'teacher'])->where('e.branch_id', '!=', $branch)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('academic_teacher_branches as l')->whereColumn('l.employee_id', 'e.id')->where('l.branch_id', $branch))
            ->orderBy('e.full_name')->get(['e.id', 'e.full_name', 'e.employee_code', 'b.name as branch']) : collect();
        $assignments = $tab === 'teaching' && $section ? $service->assignments($sectionId)->simplePaginate(20)->withQueryString() : null;
        $preview = $request->hasSession() ? $request->session()->get('academic_preview') : null;
        if (($preview['branch'] ?? null) !== $branch || ($preview['section'] ?? null) !== $sectionId || ($preview['actor'] ?? null) !== (int) $user->id) {
            $preview = null;
        }

        $today = Enrollment::today();
        $reviewState = $service->activationStatus($branch, $year, $sections->contains(fn ($s) => ! $s->archived));
        if ($year && $access['teach']) {
            $reviewState['unlinked_assignments'] = $service->unlinkedAssignmentCount($yearId, $today);
        }

        return compact('access', 'branches', 'branch', 'years', 'year', 'yearId', 'activeId', 'section', 'sectionId', 'sections', 'tab', 'periods', 'grades', 'stages', 'labels', 'review', 'roster', 'targets', 'preview', 'plansCount', 'subjects', 'catalog', 'teachers', 'otherTeachers', 'assignments', 'today', 'reviewState');
    }

    public function academicChange(Request $request, Enrollment $service, string $action): RedirectResponse
    {
        return $this->applyAcademicChange($request, $service, $action, $this->resolveAdminUser($request) ?? abort(401));
    }

    public function academicApiChange(Request $request, Enrollment $service, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['stage', 'grade', 'classify-grade', 'year', 'year-dates', 'period', 'section', 'archive', 'activate',
            'subject', 'assign', 'end-assignment', 'teacher-branch'], true), 404);
        return $this->applyAcademicChange($request, $service, $action, $request->attributes->get('authenticated_user_record') ?? abort(401), true);
    }

    private function applyAcademicChange(Request $request, Enrollment $service, string $action, object $user, bool $api = false): RedirectResponse|JsonResponse
    {
        $access = $this->academicAccess($user);
        $required = match ($action) {
            'grade', 'classify-grade', 'year', 'year-dates', 'period', 'section', 'archive', 'activate' => 'settings',
            'subject', 'assign', 'end-assignment' => 'teach',
            'place', 'move', 'preview', 'plan', 'cancel-plan' => 'enroll',
            'teacher-branch', 'stage' => 'global',
            default => abort(404),
        };
        abort_unless($access[$required], 403);
        $route = $request->validate(['branch_id' => 'required|integer|min:1', 'year' => 'nullable|integer|min:1', 'section' => 'nullable|integer|min:1', 'tab' => 'required|in:setup,roster,teaching', 'step' => 'nullable|in:stages,grades,year,sections,subjects,assignments,activate',
            'stage_id' => 'nullable|integer|min:1', 'grade_id' => 'nullable|integer|min:1']);
        $branch = (int) $route['branch_id'];
        $this->academicBranch($user, $access, $branch);
        $year = isset($route['year']) ? $service->branchYear($branch, (int) $route['year']) : null;
        $section = isset($route['section']) ? $service->section($branch, (int) $route['section']) : null;
        abort_if($section && (int) $section->branch_year_id !== (int) ($year->id ?? 0), 404);
        $actor = (int) $user->id;
        $today = Enrollment::today();
        $date = 'required|date_format:Y-m-d';
        if ($action === 'preview') {
            abort_unless($section, 404);
            $in = $request->validate(['students' => 'required|array|min:1|max:20', 'students.*' => 'required|integer|distinct|min:1', 'destination' => 'required|integer|min:1', 'mode' => 'required|in:advance,repeat']);
            $targetBranch = DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')->where('s.id', $in['destination'])->value('y.branch_id') ?? abort(404);
            $this->academicBranch($user, $access, (int) $targetBranch);
            $target = $service->section($targetBranch, $in['destination']);
            if ($target->year_state !== 'draft' || $target->archived || ! $target->grade_active) {
                $service->fail('اختار فصل في السنة الجاية تحت التجهيز.');
            }
            $targetYearName = DB::table('academic_years')->where('id', $target->year_id)->value('name');
            $sourceYearName = DB::table('academic_years')->where('id', $section->year_id)->value('name');
            if ($targetYearName <= $sourceYearName || ($in['mode'] === 'repeat') !== ($target->grade === $section->grade)) {
                $service->fail('اختار سنة لاحقة، وراجع الصف المطلوب للترفيع أو الإعادة.');
            }
            $previewStudents = [];
            $found = DB::table('students')->where('branch_id', $branch)->where('status', 'active')->whereIn('id', $in['students'])->orderBy('full_name')->orderBy('id')->get(['id', 'full_name', 'grade_level']);
            abort_unless($found->count() === count($in['students']), 404);
            foreach ($found as $student) {
                $current = $service->current($student->id);
                abort_unless($current && (int) $current->section_id === (int) $section->id, 422, 'الكشف اتغيّر. راجعه تاني.');
                $previewStudents[$student->id] = ['prior' => $current->id, 'name' => $student->full_name];
            }
            $request->session()->put('academic_preview', ['key' => (string) Str::uuid(), 'actor' => $actor, 'branch' => $branch, 'section' => (int) $section->id, 'target' => (int) $target->id, 'target_branch' => (int) $targetBranch,
                'mode' => $in['mode'], 'students' => $previewStudents, 'target_label' => $target->grade.' '.$target->name, 'target_branch_name' => DB::table('branches')->where('id', $targetBranch)->value('name'),
                'target_year_name' => $targetYearName, 'starts_on' => $target->starts_on]);

            return redirect()->route('admin.academic', $route + ['preview' => 1]);
        }

        $message = $service->atomic(function () use ($request, $service, $action, $branch, $year, $section, $access, $user, $actor, $today, $date, &$route) {
            // Repeat reads inside serialized write scope; UI reads are not preconditions.
            if ($year) {
                $year = $service->branchYear($branch, $year->id);
            }
            if ($section) {
                $section = $service->section($branch, $section->id);
            }
            $catalogAudit = [];
            $result = (function () use ($request, $service, $action, $branch, $year, $section, $access, $user, $actor, $today, $date, &$route, &$catalogAudit) {
                switch ($action) {
                    case 'stage':
                        $name = $request->validate(['stage_name' => 'required|string|min:2|max:60'])['stage_name'];
                        $id = app(AcademicStages::class)->createStage($name);
                        $catalogAudit = ['branch_id' => null, 'entity_type' => 'academic_stage', 'entity_id' => $id];

                        return 'اتحفظت المرحلة. تقدر تختارها عند إضافة صف.';
                    case 'grade':
                        $in = $request->validate(['grade_name' => 'required|string|min:2|max:80', 'academic_stage_id' => 'required|integer|min:1']);
                        $stages = app(AcademicStages::class);
                        $stage = $stages->stage((int) $in['academic_stage_id']);
                        $id = $stages->createGrade($branch, $in['grade_name'], $stage);
                        $catalogAudit = ['entity_type' => 'grade_level', 'entity_id' => $id];

                        return 'اتحفظ الصف. تقدر تختاره عند إضافة فصل.';
                    case 'classify-grade':
                        $in = $request->validate(['grade_id' => 'required|integer|min:1', 'academic_stage_id' => 'required|integer|min:1']);
                        $grade = $service->grade($branch, (int) $in['grade_id']);
                        $stage = app(AcademicStages::class)->stage((int) $in['academic_stage_id']);
                        DB::table('grade_levels')->where('id', $grade->id)->update(['academic_stage_id' => $stage->id, 'stage' => $stage->name, 'updated_at' => now()]);
                        $catalogAudit = ['entity_type' => 'grade_level', 'entity_id' => $grade->id];

                        return 'اتربط الصف بالمرحلة. الفصول والسجلات زي ما هي.';
                    case 'year':
                        $name = $request->validate(['name' => 'required|string|max:16'])['name'];
                        $request->merge(['name' => GuardianDirectory::digits(trim($name))]);
                        $in = $request->validate(['name' => ['required', 'regex:/\A[0-9]{4}-[0-9]{4}\z/'], 'starts_on' => $date, 'ends_on' => "$date|after_or_equal:starts_on"]);
                        [$from,$to] = array_map('intval', explode('-', $in['name']));
                        if ($from < 2000 || $from > 2200 || $to !== $from + 1 || ! in_array((int) substr($in['starts_on'], 0, 4), [$from, $to], true) || (int) substr($in['ends_on'], 0, 4) > $to) {
                            $service->fail('اكتب سنتين متتاليتين، وخلي التواريخ داخل السنة المختارة.');
                        }
                        $id = DB::table('academic_years')->where('name', $in['name'])->value('id') ?? DB::table('academic_years')->insertGetId(['name' => $in['name']]);
                        if (DB::table('academic_branch_years')->where(['branch_id' => $branch, 'year_id' => $id])->exists()) {
                            $service->fail('السنة دي متجهزة للفرع بالفعل.');
                        }
                        $route['year'] = DB::table('academic_branch_years')->insertGetId(['branch_id' => $branch, 'year_id' => $id, 'starts_on' => $in['starts_on'], 'ends_on' => $in['ends_on']]);
                        unset($route['section']);

                        return 'اتجهزت السنة للفرع. ما اتفعّلت لسه.';
                    case 'year-dates':
                        abort_unless($year && $year->state === 'draft', 404);
                        $in = $request->validate(['starts_on' => $date, 'ends_on' => "$date|after_or_equal:starts_on"]);
                        [$from, $to] = array_map('intval', explode('-', DB::table('academic_years')->where('id', $year->year_id)->value('name')));
                        if ((int) substr($in['starts_on'], 0, 4) < $from || (int) substr($in['ends_on'], 0, 4) > $to) {
                            $service->fail('خلي التواريخ داخل السنة المختارة.');
                        }
                        $sectionIds = DB::table('academic_sections')->where('branch_year_id', $year->id)->select('id');
                        if (DB::table('academic_periods')->where('branch_year_id', $year->id)->exists() || DB::table('academic_placements')->whereIn('section_id', clone $sectionIds)->where('state', '!=', 'cancelled')->exists() || DB::table('academic_teaching_assignments')->whereIn('section_id', $sectionIds)->exists()) {
                            $service->fail('تواريخ السنة مرتبطة بفترات أو قيود أو إسناد. راجعها قبل تغيير حدود السنة.');
                        }
                        DB::table('academic_branch_years')->where('id', $year->id)->update($in);

                        return 'اتعدّلت تواريخ السنة لهذا الفرع.';
                    case 'period':
                        abort_unless($year && $year->state !== 'closed', 404);
                        $in = $request->validate(['name' => 'required|string|max:80', 'starts_on' => $date, 'ends_on' => "$date|after_or_equal:starts_on"]);
                        if ($in['starts_on'] < $year->starts_on || $in['ends_on'] > $year->ends_on || DB::table('academic_periods')->where('branch_year_id', $year->id)
                            ->where(fn ($q) => $q->where('name', $in['name'])->orWhere(fn ($q) => $q->where('starts_on', '<=', $in['ends_on'])->where('ends_on', '>=', $in['starts_on'])))->exists()) {
                            $service->fail('راجع اسم الفترة وتواريخها. الفترة تكون داخل السنة ومن غير تداخل.');
                        }
                        DB::table('academic_periods')->insert($in + ['branch_year_id' => $year->id]);

                        return 'اتحفظت الفترة الدراسية.';
                    case 'section':
                        abort_unless($year && $year->state !== 'closed', 404);
                        $in = $request->validate(['grade_id' => 'required|integer|min:1', 'name' => 'required|string|max:48']);
                        $service->grade($branch, $in['grade_id']);
                        $row = $in + ['branch_year_id' => $year->id];
                        if (DB::table('academic_sections')->where($row)->exists()) {
                            $service->fail('الفصل ده موجود للصف في السنة دي.');
                        }
                        $route['section'] = DB::table('academic_sections')->insertGetId($row);

                        return 'اتحفظ الفصل.';
                    case 'archive':
                        abort_unless($section, 404);
                        if (DB::table('academic_placements')->where('section_id', $section->id)->whereIn('state', ['current', 'planned'])->exists()) {
                            $service->fail('انقل الطلاب أو راجع القيود المجهزة قبل أرشفة الفصل.');
                        }
                        if (DB::table('academic_teaching_assignments')->where('section_id', $section->id)->where('ends_before', '>', $today)->exists()) {
                            $service->fail('راجع الإسناد الشغّال أو المجهز للمعلمين قبل أرشفة الفصل.');
                        }
                        DB::table('academic_sections')->where('id', $section->id)->update(['archived' => true]);

                        return 'اتأرشف الفصل من غير حذف سجله.';
                    case 'activate':
                        abort_unless($year, 404);
                        $request->validate(['confirm' => 'accepted']);
                        $count = $service->activate($branch, $year->id);

                        return "اتفعّلت السنة للفرع. القيود المجهزة البدت: $count.";
                    case 'place':
                        abort_unless($section, 404);
                        $in = $request->validate(['student' => 'required|integer|min:1', 'starts_on' => $date]);
                        $service->place($branch, $in['student'], $section->id, $in['starts_on'], $actor);

                        return 'اتحفظ قيد الطالب.';
                    case 'move':
                        abort_unless($section, 404);
                        $in = $request->validate(['student' => 'required|integer|min:1', 'destination' => 'required|integer|min:1', 'starts_on' => $date]);
                        $old = $service->current($in['student']);
                        abort_unless($old && (int) $old->section_id === (int) $section->id, 404);
                        $target = DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')->where('s.id', $in['destination'])->value('y.branch_id') ?? abort(404);
                        $this->academicBranch($user, $access, (int) $target);
                        $service->move($branch, $target, $in['student'], $in['destination'], $in['starts_on'], $actor);

                        return 'اتنقل الطالب، وتاريخ الفصل السابق محفوظ.';
                    case 'plan':
                        $key = $request->validate(['preview_key' => 'required|uuid'])['preview_key'];
                        $saved = $request->session()->get('academic_preview');
                        abort_unless($section && ($saved['key'] ?? null) === $key && ($saved['actor'] ?? null) === $actor && $saved['branch'] === $branch && $saved['section'] === (int) $section->id, 422, 'عاين الكشف أولاً.');
                        $this->academicBranch($user, $access, $saved['target_branch']);
                        $service->plan($branch, $saved['target_branch'], $saved['target'], array_map(fn ($data) => $data['prior'], $saved['students']), $saved['mode'], $actor, $saved['starts_on']);

                        return 'اتجهز القيد للسنة الجاية. الكشف الحالي ما اتغيّر.';
                    case 'cancel-plan':
                        abort_unless($section, 404);
                        $in = $request->validate(['placement' => 'required|integer|min:1']);
                        abort_unless(DB::table('academic_placements')->where(['id' => $in['placement'], 'section_id' => $section->id, 'state' => 'planned'])->update(['state' => 'cancelled']), 404);

                        return 'اتلغى القيد المجهز من غير تغيير القيد الحالي.';
                    case 'subject':
                        abort_unless($section && $year->state !== 'closed' && ! $section->archived, 404);
                        $in = $request->validate(['name' => 'required|string|max:120']);
                        $subject = DB::table('academic_subjects')->where('name', $in['name'])->value('id') ?? DB::table('academic_subjects')->insertGetId($in);
                        DB::table('academic_grade_subjects')->insertOrIgnore(['branch_year_id' => $year->id, 'grade_id' => $section->grade_id, 'subject_id' => $subject]);

                        return 'المادة جاهزة لكل فصول الصف في الفرع والسنة دي.';
                    case 'teacher-branch':
                        $in = $request->validate(['employee' => 'required|integer|min:1']);
                        abort_unless(DB::table('employees')->where(['id' => $in['employee'], 'status' => 'active', 'role_code' => 'teacher'])->where('branch_id', '!=', $branch)->exists(), 404);
                        DB::table('academic_teacher_branches')->insertOrIgnore(['employee_id' => $in['employee'], 'branch_id' => $branch, 'approved_by' => $actor]);

                        return 'المعلم بقى متاح للإسناد في الفرع ده من غير تغيير ملفه أو صلاحياته.';
                    case 'assign':
                        abort_unless($section, 404);
                        $in = $request->validate(['subject' => 'required|integer|min:1', 'employee' => 'required|integer|min:1', 'starts_on' => $date, 'ends_before' => "$date|after:starts_on"]);
                        $service->assign($branch, $section->id, $in['subject'], $in['employee'], $in['starts_on'], $in['ends_before'], $actor);

                        return 'اتحفظ إسناد المعلم.';
                    case 'end-assignment':
                        abort_unless($section, 404);
                        $in = $request->validate(['assignment' => 'required|integer|min:1', 'ends_before' => $date]);
                        $service->endAssignment($branch, $section->id, $in['assignment'], $in['ends_before']);

                        return 'اتحفظ تاريخ انتهاء الإسناد. سجل المعلم محفوظ.';
                }
                abort(404);
            })();
            DB::table('audit_logs')->insert($catalogAudit + ['branch_id' => $branch, 'action' => 'academic_'.str_replace('-', '_', $action), 'user_id' => $actor, 'entity_type' => 'academic_workspace', 'entity_id' => $route['section'] ?? $route['year'] ?? null,
                'payload' => json_encode(['year' => $route['year'] ?? null, 'section' => $route['section'] ?? null], JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $result;
        });
        if ($action === 'plan') {
            $request->session()->forget('academic_preview');
        }

        if ($api) {
            return response()->json(['message' => $message, 'context' => $route])->header('Cache-Control', 'private, no-store');
        }
        return redirect()->route('admin.academic', $route)->with('status_msg', $message);
    }
}
