<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Accounting\AnnualInvoiceService;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\InvoiceRegister;
use App\Services\Accounting\OtherRevenueCategoryService;
use App\Services\Accounting\OtherRevenueCorrectionService;
use App\Services\Accounting\OtherRevenueService;
use App\Services\Accounting\StudentCreditService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\PaymentReceiptReviewService;
use App\Services\Academics\AcademicSchedule;
use App\Services\Academics\ExamRounds;
use App\Services\Academics\LearningClassroom;
use App\Services\Academics\Enrollment;
use App\Services\Academics\TeacherCover;
use App\Services\Academics\TeacherWorkspace;
use App\Services\Ai\GeminiProxyService;
use App\Services\AuditLogger;
use App\Services\InvoicePrintMetadata;
use App\Services\PermissionCatalog;
use App\Services\StaffCredentials;
use App\Services\SudaneseVisualPackService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Web Admin Dashboard (/admin) for managing the multi-branch School ERP via browser.
 */
class AdminDashboardController extends Controller
{
    use AdminFinancialReports, AdminInvoiceTax, AdminOperatingExpenses, AdminAdmissions, AdminAcademicEnrollment, AdminStudentProfile, AdminAcademicSchedule, AdminHr;

    private const SESSION_USER_KEY = 'admin_user_id';
    private const SESSION_BRANCH_KEY = 'admin_branch_id';
    private const PORTAL_ROLES = ['guardian', 'student'];

    public function showLogin(Request $request): View|RedirectResponse
    {
        if ($this->resolveAdminUser($request)) {
            return redirect('/admin');
        }

        PermissionCatalog::ensureDefaultsSeeded();
        $institution = DB::table('institution_settings')->first();

        return view('admin.login', [
            'institution' => $institution,
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = DB::table('users')->where('email', $credentials['email'])->first();

        if (!$user || StaffCredentials::expired($user) || !Hash::check($credentials['password'], $user->password)) {
            AuditLogger::logAction(
                $request,
                'admin_web_login_failed',
                'user',
                $user?->id ? (int) $user->id : 0,
                ['email' => $credentials['email']],
                $user?->branch_id ? (int) $user->branch_id : null,
                [
                    'id' => $user?->id ? (int) $user->id : null,
                    'name' => $user?->name ?? $credentials['email'],
                    'role' => $user?->role ?? 'anonymous',
                    'branch_id' => $user?->branch_id ? (int) $user->branch_id : null,
                ]
            );
            return redirect('/admin/login')
                ->withInput($request->only('email'))
                ->with('error_msg', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.');
        }

        if (in_array($user->role, self::PORTAL_ROLES, true)) {
            return redirect('/admin/login')
                ->withInput($request->only('email'))
                ->with('error_msg', 'بوابة الإدارة مخصصة للموظفين والإداريين فقط؛ يرجى استخدام بوابة ولي الأمر أو الطالب.');
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_USER_KEY, $user->id);
        $request->session()->put('admin_auth_version', $user->auth_version);
        $request->session()->forget(self::SESSION_BRANCH_KEY);

        AuditLogger::logAction(
            $request,
            'admin_web_login_success',
            'user',
            (int) $user->id,
            ['email' => $user->email],
            $user->branch_id ? (int) $user->branch_id : null,
            [
                'id' => (int) $user->id,
                'name' => $user->name,
                'role' => $user->role,
                'branch_id' => $user->branch_id ? (int) $user->branch_id : null,
            ]
        );

        if (StaffCredentials::resetRequired($user)) {
            return redirect()->route('admin.staff.password');
        }
        if ($user->role === 'teacher') {
            return redirect()->route('admin.teacher.home');
        }

        $settings = DB::table('institution_settings')->first();
        if ($user->role === 'super_admin' && empty($settings?->setup_completed) && !DB::table('branches')->exists()) {
            return redirect('/setup');
        }

        return redirect('/admin')->with('status_msg', 'تم تسجيل الدخول بنجاح.');
    }

    public function showStaffPassword(Request $request): Response|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }

        return response()->view('admin.staff-password', ['requiresReset' => StaffCredentials::resetRequired($user)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function changeStaffPassword(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request) ?? abort(401);
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:12', 'max:72', 'confirmed',
                function (string $attribute, string $value, \Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail('كلمة المرور طويلة جداً.');
                    }
                }],
        ]);
        $version = StaffCredentials::change($user, $data['current_password'], $data['new_password']);
        $request->session()->regenerate(true);
        $request->session()->put('admin_auth_version', $version);
        AuditLogger::logAction($request, 'auth_password_changed', 'user', (int) $user->id);

        return redirect('/admin');
    }

    public function logout(Request $request): RedirectResponse
    {
        AuditLogger::logAction($request, 'admin_web_logout', 'user', (int) ($request->session()->get(self::SESSION_USER_KEY) ?? 0));
        $request->session()->forget([self::SESSION_USER_KEY, self::SESSION_BRANCH_KEY]);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/admin/login')->with('status_msg', 'تم تسجيل الخروج بنجاح.');
    }

    public function switchBranch(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        if (!$this->isGlobalScope($user)) {
            return redirect()->back()->with('error_msg', 'غير مصرح لك بتبديل الفرع (عزل الأفرع مفعّل).');
        }

        $branchInput = $request->input('branch_id');
        if ($branchInput === null || $branchInput === '' || $branchInput === 'all') {
            $request->session()->forget(self::SESSION_BRANCH_KEY);
        } else {
            $branchId = (int) $branchInput;
            $exists = DB::table('branches')->where('id', $branchId)->exists();
            if ($exists) {
                $request->session()->put(self::SESSION_BRANCH_KEY, $branchId);
            }
        }

        return redirect()->back();
    }

    public function overview(Request $request): View|Response|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        if ($user->role === 'teacher') {
            $workspace = app(TeacherWorkspace::class)->home($user);
            // Use the same scoped occurrence reader as the timetable-change screen.
            $todaySlots = array_key_exists('cover_inbox', $workspace) ? app(TeacherCover::class)->todayForTeacher($user) : null;
            if ($todaySlots === null) {
                unset($workspace['cover_inbox']);
            }

            return response()->view('admin.teacher-home', [
                'workspace' => $workspace, 'todaySlots' => $todaySlots, 'schoolDate' => Enrollment::today(),
            ])->header('Cache-Control', 'private, no-store');
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);
        // لو الحساب محاسب بنطاق صفوف، أرقام المالية في النظرة العامة تخص صفوفه بس.
        $gradeNames = $this->financeGradeNames($request, $user);

        $branchesCount = $branchId !== null
            ? 1
            : DB::table('branches')->where('is_active', true)->count();

        $activeStudentsCount = DB::table('students')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($gradeNames !== [], fn ($q) => $q->whereIn('grade_level', $gradeNames))
            ->where('status', 'active')
            ->count();

        $currencyTotals = DB::table('invoices')->where(fn ($q) => $q->whereNull('state')->orWhere('state', '!=', 'draft'))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($gradeNames !== [], fn ($q) => $q->whereIn('student_id', DB::table('students')->select('id')->whereIn('grade_level', $gradeNames)))
            ->selectRaw('currency_code, COALESCE(SUM(net_amount), 0) as billed, COALESCE(SUM(paid_amount), 0) as collected')
            ->groupBy('currency_code')
            ->get()
            ->map(function ($row) {
                $billed = round((float) $row->billed, 2);
                $collected = round((float) $row->collected, 2);
                return (object) [
                    'currency_code' => $row->currency_code,
                    'billed' => $billed,
                    'collected' => $collected,
                    'outstanding' => max(0, round($billed - $collected, 2)),
                ];
            });

        $pendingNoticesCount = DB::table('payment_notices')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($gradeNames !== [], fn ($q) => $q->whereIn('invoice_id', DB::table('invoices')->select('id')->whereIn('student_id', DB::table('students')->select('id')->whereIn('grade_level', $gradeNames))))
            ->where('status', 'pending')
            ->count();

        $employeesCount = DB::table('employees')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'active')
            ->count();

        $usageMonth = now()->format('Y-m');
        $aiUsage = $this->getAiUsageSummary($usageMonth);

        $recentAuditLogs = DB::table('audit_logs')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        return view('admin.overview', $this->viewData($request, $user, 'overview', [
            'branchesCount' => $branchesCount,
            'activeStudentsCount' => $activeStudentsCount,
            'currencyTotals' => $currencyTotals,
            'pendingNoticesCount' => $pendingNoticesCount,
            'employeesCount' => $employeesCount,
            'aiUsage' => $aiUsage,
            'recentAuditLogs' => $recentAuditLogs,
        ]));
    }

    public function teacherRoster(Request $request, int $section, int $subject, TeacherWorkspace $workspace): Response
    {
        $user = $this->resolveAdminUser($request) ?? abort(401);
        abort_unless($user->role === 'teacher' && in_array('students.view', PermissionCatalog::permissionsForRole($user->role), true), 403);

        return response()->view('admin.teacher-roster', $workspace->roster($user, $section, $subject))
            ->header('Cache-Control', 'private, no-store');
    }

    public function branches(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'branches')) {
            return $deny;
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);

        $branchesList = DB::table('branches')
            ->when($branchId !== null, fn ($q) => $q->where('id', $branchId))
            ->orderBy('id')
            ->get()
            ->map(function ($branch) {
                $branch->students_count = DB::table('students')
                    ->where('branch_id', $branch->id)
                    ->where('status', 'active')
                    ->count();
                return $branch;
            });

        $search = trim((string) $request->input('q', ''));
        $statusFilter = (string) $request->input('status', '');
        $gradeFilter = trim((string) $request->input('grade_level', ''));

        $students = DB::table('students')
            ->join('branches', 'students.branch_id', '=', 'branches.id')
            ->leftJoin('guardians', 'students.guardian_id', '=', 'guardians.id')
            ->when($branchId !== null, fn ($q) => $q->where('students.branch_id', $branchId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('students.full_name', 'like', "%{$search}%")
                        ->orWhere('students.academic_code', 'like', "%{$search}%")
                        ->orWhere('guardians.full_name', 'like', "%{$search}%");
                });
            })
            ->when($statusFilter !== '', fn ($q) => $q->where('students.status', $statusFilter))
            ->when($gradeFilter !== '', fn ($q) => $q->where('students.grade_level', $gradeFilter))
            ->select(
                'students.*',
                'branches.name as branch_name',
                'guardians.full_name as guardian_name',
                'guardians.phone as guardian_phone'
            )
            ->orderByDesc('students.id')
            ->limit(60)
            ->get();

        $studentIds = $students->pluck('id')->all();
        $guardianIds = $students->pluck('guardian_id')->filter()->unique()->all();

        $studentPortalIds = empty($studentIds)
            ? []
            : DB::table('users')->whereIn('student_id', $studentIds)->pluck('student_id')->all();
        $guardianPortalIds = empty($guardianIds)
            ? []
            : DB::table('users')->whereIn('guardian_id', $guardianIds)->pluck('guardian_id')->all();

        $grantedStudentIds = DB::table('guardian_portal_grants as g')
            ->join('users as u', 'u.id', '=', 'g.user_id')
            ->join('student_guardian_links as l', fn ($join) => $join->on('l.student_id', '=', 'g.student_id')->on('l.guardian_id', '=', 'g.guardian_id'))
            ->whereIn('g.student_id', $studentIds)->whereColumn('u.guardian_id', 'g.guardian_id')
            ->where(['l.verified' => true, 'u.role' => 'guardian'])->whereIn('l.relationship', ['father', 'mother'])
            ->pluck('g.student_id')->flip();
        $students = $students->map(function ($student) use ($studentPortalIds, $guardianPortalIds, $grantedStudentIds) {
            $student->has_student_portal = in_array($student->id, $studentPortalIds, true);
            $student->has_guardian_portal = $grantedStudentIds->has($student->id)
                || ($student->guardian_id && in_array($student->guardian_id, $guardianPortalIds, true));
            return $student;
        });

        $gradeLevels = DB::table('students')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->select('grade_level')
            ->distinct()
            ->pluck('grade_level');

        return view('admin.branches', $this->viewData($request, $user, 'branches', [
            'branchesList' => $branchesList,
            'students' => $students,
            'gradeLevels' => $gradeLevels,
            'filters' => [
                'q' => $search,
                'status' => $statusFilter,
                'grade_level' => $gradeFilter,
            ],
        ]));
    }

    public function storeBranch(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        if ($user->role !== 'super_admin' && !in_array('branches.manage', $perms, true)) {
            abort(403, 'غير مصرح لك بإنشاء أفرع جديدة.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20', 'unique:branches,code'],
            'city' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'currency_code' => ['required', 'string', 'size:3'],
        ]);

        $branchId = DB::table('branches')->insertGetId([
            'name' => trim($validated['name']),
            'code' => strtoupper(trim($validated['code'])),
            'city' => trim($validated['city']),
            'country' => trim($validated['country']),
            'currency_code' => strtoupper(trim($validated['currency_code'])),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'branch_id' => $branchId,
            'user_id' => $user->id,
            'action' => 'branch_created',
            'entity_type' => 'branch',
            'entity_id' => $branchId,
            'payload' => json_encode(['code' => strtoupper(trim($validated['code']))], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return redirect('/admin/branches')->with('status_msg', 'تمت إضافة الفرع الجديد بنجاح.');
    }

    public function finance(Request $request, BankPaymentService $payments): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'finance')) {
            return $deny;
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $filters = $request->validate([
            'invoice_q' => ['nullable', 'string', 'min:2', 'max:100'],
            'invoice_cursor' => ['nullable', 'string', 'max:180'],
            'invoice_status' => ['nullable', 'in:'.implode(',', InvoiceRegister::STATES)],
            'notice_status' => ['nullable', 'in:pending,approved,rejected'],
        ]);
        $invoiceStatus = $filters['invoice_status'] ?? '';
        $invoiceSearch = trim($filters['invoice_q'] ?? '');
        $noticeStatus = $filters['notice_status'] ?? '';
        $canViewInvoices = $this->canViewInvoices($user);
        $gradeNames = $this->financeGradeNames($request, $user);
        $invoices = $canViewInvoices ? InvoiceRegister::cursorPage(
            InvoiceRegister::filter(InvoiceRegister::query($branchId, $gradeNames), $branchId, $invoiceSearch, $invoiceStatus),
            25, 'invoice_cursor', $filters['invoice_cursor'] ?? null,
        )->withPath(route('admin.invoices.index'))->withQueryString()->fragment('invoice-register') : null;

        $notices = DB::table('payment_notices')
            ->join('invoices', 'payment_notices.invoice_id', '=', 'invoices.id')
            ->join('students', 'invoices.student_id', '=', 'students.id')
            ->join('guardians', 'payment_notices.guardian_id', '=', 'guardians.id')
            ->join('branches', 'payment_notices.branch_id', '=', 'branches.id')
            ->where('payment_notices.branch_id', $this->canReconcile($user) ? ($branchId ?? 0) : 0)
            ->when($gradeNames !== [], fn ($q) => $q->whereIn('invoices.student_id', DB::table('students')->select('id')->whereIn('grade_level', $gradeNames)))
            ->when($noticeStatus !== '', fn ($q) => $q->where('payment_notices.status', $noticeStatus))
            ->select(
                'payment_notices.*',
                'invoices.invoice_number',
                'invoices.currency_code',
                'invoices.net_amount as invoice_net_amount',
                'invoices.paid_amount as invoice_paid_amount',
                'invoices.state as invoice_state', 'invoices.status as invoice_status',
                'students.full_name as student_name',
                'guardians.full_name as guardian_name',
                'branches.name as branch_name'
            )
            ->orderByRaw("CASE WHEN payment_notices.status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('payment_notices.id')
            ->limit(50)
            ->get()
            ->map(function ($notice) {
                $notice->has_receipt_image = !empty($notice->receipt_image_path ?? null);
                return $notice;
            });

        return view('admin.finance', $this->viewData($request, $user, 'finance', [
            'invoices' => $invoices,
            'canViewInvoices' => $canViewInvoices,
            'canConfigureInvoiceTax' => $branchId !== null && $this->canConfigureInvoiceTax($user),
            'canEnterExpenses' => $this->expenseCanEnter($user),
            'canRecordOtherRevenue' => $this->canRecordOtherRevenue($user),
            'notices' => $payments->withNoticeEvidence($notices),
            'financeScopeGrades' => $gradeNames,
            'bankDateReview' => $branchId !== null && $this->canReconcile($user) ? BankPaymentService::accountingDateReview($branchId)->orderByDesc('statement.id')->simplePaginate(20, ['*'], 'bank_date_page')->withQueryString()->fragment('bank-date-review') : null,
            'bankBranchMissing' => $branchId === null,
            'canReconcile' => $this->canReconcile($user),
            'filters' => [
                'invoice_status' => $invoiceStatus,
                'invoice_q' => $invoiceSearch,
                'notice_status' => $noticeStatus,
            ],
        ]));
    }

    public function otherRevenueCategories(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canManageOtherRevenueCategories($user), 403);

        return view('admin.other-revenue-categories', $this->viewData($request, $user, 'finance', [
            'categories' => OtherRevenueCategoryService::query()->orderByDesc('is_active')->orderBy('name')->simplePaginate(30),
        ]));
    }

    public function addOtherRevenueCategory(Request $request, OtherRevenueCategoryService $categories): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canManageOtherRevenueCategories($user), 403);
        $input = $request->validate(['name' => ['required', 'string', 'max:100'], 'revenue_type' => ['required', 'in:ordinary,external']]);
        $categories->add($request, $input['name'], $input['revenue_type'] === 'external');

        return redirect()->route('admin.other-revenue.categories')->with('status_msg', 'تمت إضافة التصنيف إلى قائمة المؤسسة.');
    }

    public function setOtherRevenueCategoryStatus(Request $request, int $id, OtherRevenueCategoryService $categories): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canManageOtherRevenueCategories($user), 403);
        $input = $request->validate(['status' => ['required', 'in:active,archived']]);
        $categories->setActive($request, $id, $input['status'] === 'active');
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.other-revenue.categories')->with('status_msg', 'تم تحديث إتاحة التصنيف للمسودات الجديدة.');
    }

    private function canManageOtherRevenueCategories(object $user): bool
    {
        return $this->isGlobalScope($user) && $this->canRecordOtherRevenue($user) && $this->canPostOtherRevenue($user);
    }

    public function otherRevenue(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canRecordOtherRevenue($user), 403);
        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $filters = $request->validate([
            'state' => ['nullable', 'in:'.implode(',', array_keys(OtherRevenueService::REGISTER_STATES))],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from_date') ? ['after_or_equal:from_date'] : [])],
        ]);
        $branch = $branchId === null ? null : DB::table('branches')->where('id', $branchId)->firstOrFail();
        $from = $filters['from_date'] ?? null;
        $to = $filters['to_date'] ?? null;
        $rows = OtherRevenueService::filterDates(OtherRevenueService::query($branchId), $from, $to)
            ->join('branches', 'branches.id', '=', 'other_revenue_receipts.branch_id')
            ->when($filters['state'] ?? null, function ($q, $status) {
                $reversed = DB::table('other_revenue_corrections')->select('reversal_receipt_id')->whereNotNull('reversal_receipt_id');

                return match ($status) {
                    'reversed' => $q->whereIn('other_revenue_receipts.id', $reversed),
                    'posted' => $q->where('state', 'posted')->whereNotIn('other_revenue_receipts.id', $reversed),
                    default => $q->where('state', $status),
                };
            })
            ->orderByDesc('other_revenue_receipts.id')->simplePaginate(25, ['other_revenue_receipts.*', 'branches.name as branch_name'])->withQueryString();

        $latestCorrections = DB::table('other_revenue_corrections')
            ->whereIn('id', DB::table('other_revenue_corrections')->whereIn('receipt_id', $rows->pluck('id'))->groupBy('receipt_id')->selectRaw('MAX(id)'))
            ->get()->keyBy('receipt_id');

        return view('admin.other-revenue', $this->viewData($request, $user, 'finance', [
            'branch' => $branch, 'rows' => $rows, 'filters' => $filters,
            'canManageCategories' => $this->canManageOtherRevenueCategories($user), 'latestCorrections' => $latestCorrections,
            'categoryNames' => OtherRevenueCategoryService::query()->pluck('name', 'id'),
            'activeCategories' => OtherRevenueCategoryService::query()->where('is_active', true)->orderBy('name')->get(),
            'totals' => OtherRevenueService::totals($branchId, $from, $to),
        ]));
    }

    public function createOtherRevenue(Request $request, OtherRevenueService $service): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canRecordOtherRevenue($user), 403);
        $input = $request->validate(OtherRevenueService::createRules());
        $branch = $this->otherRevenueMutationBranch($request, $user, (int) $input['branch_id']);
        $id = $service->create($request, $branch, (int) $user->id, $user->name, $input);
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.other-revenue.show', ['id' => $id])->with('status_msg', 'المسودة محفوظة في السجل. لا تُحتسب إيراداً ما لم تُرحّل.');
    }

    public function showOtherRevenue(Request $request, int $id, OtherRevenueService $service): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $row = $this->otherRevenueForAdmin($request, $user, $id);
        $branch = $this->resolveEffectiveBranchId($request, $user);
        $canApprove = $this->canPostOtherRevenue($user);
        $selected = $branch === (int) $row->branch_id;
        $needsDifferentApprover = $row->is_external && (int) $row->created_by === (int) $user->id;
        $hasEvidence = OtherRevenueService::hasEvidence($id);

        return view('admin.other-revenue-detail', $this->viewData($request, $user, 'finance', [
            'row' => $row, 'canApprove' => $canApprove, 'selected' => $selected,
            'needsDifferentApprover' => $needsDifferentApprover, 'hasEvidence' => $hasEvidence,
            'canDiscard' => $selected && ($canApprove || (int) $row->created_by === (int) $user->id),
            'statement' => $selected && $canApprove && ! $needsDifferentApprover ? $service->matchingStatement($row) : null,
            'corrections' => OtherRevenueCorrectionService::history((int) $row->branch_id, $id),
            'categories' => OtherRevenueCategoryService::query()->orderBy('name')->get()->keyBy('id'),
        ]));
    }

    public function otherRevenueEvidence(Request $request, int $id): Response|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $this->otherRevenueForAdmin($request, $user, $id);
        $evidence = DB::table('other_revenue_evidence')->where('receipt_id', $id)->firstOrFail();
        $extension = match ($evidence->mime_type) {
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', default => abort(404),
        };

        return response(base64_decode($evidence->content_base64, true), 200, [
            'Content-Type' => $evidence->mime_type,
            'Content-Disposition' => 'attachment; filename="receipt-evidence.'.$extension.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function actOnOtherRevenue(Request $request, int $id, string $action, OtherRevenueService $service): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $row = $this->otherRevenueForAdmin($request, $user, $id);
        $branch = $this->otherRevenueMutationBranch($request, $user, (int) $row->branch_id);
        $canApprove = $this->canPostOtherRevenue($user);
        $return = redirect()->route('admin.other-revenue.show', ['id' => $id]);
        if ($action === 'post') {
            abort_unless($canApprove, 403);
            $input = $request->validate([
                'reviewed' => ['required', 'accepted'], 'statement_id' => ['nullable', 'integer', 'min:1'],
            ]);
            $number = $service->post($request, $branch, $id, (int) $user->id, $user->name, isset($input['statement_id']) ? (int) $input['statement_id'] : null);
            $request->attributes->set('audit_logged', true);

            return $return->with('status_msg', 'سند القبض المرحّل: '.$number);
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $service->discard($request, $branch, $id, (int) $user->id, $canApprove, $input['reason']);
        $request->attributes->set('audit_logged', true);

        return $return->with('status_msg', 'تم إلغاء المسودة دون إنشاء قيد مالي.');
    }

    public function correctOtherRevenue(Request $request, int $id, OtherRevenueCorrectionService $corrections): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $row = $this->otherRevenueForAdmin($request, $user, $id);
        abort_unless($this->canPostOtherRevenue($user), 403);
        $branch = $this->otherRevenueMutationBranch($request, $user, (int) $row->branch_id);
        $input = $request->validate(OtherRevenueCorrectionService::rules());
        $corrections->correct($request, $branch, $id, (int) $user->id, $user->name, $input);
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.other-revenue.show', ['id' => $id])
            ->with('status_msg', 'حُفظ تصحيح مرتبط بالسند الأصلي. لم تُرد أو تُحوّل أموال.');
    }

    private function canRecordOtherRevenue(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return ($user->branch_id !== null || $this->isGlobalScope($user))
            && in_array($role, ['super_admin', 'finance_manager', 'accountant'], true)
            && in_array('payments.reconcile', PermissionCatalog::permissionsForRole($role), true)
            && Schema::hasTable('other_revenue_receipts') && Schema::hasTable('other_revenue_corrections')
            && Schema::hasTable('other_revenue_categories');
    }

    private function canPostOtherRevenue(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return in_array($role, ['super_admin', 'finance_manager'], true)
            && in_array('fiscal.close', PermissionCatalog::permissionsForRole($role), true);
    }

    private function otherRevenueForAdmin(Request $request, object $user, int $id): object
    {
        abort_unless($this->canRecordOtherRevenue($user), 403);
        if (! $request->isMethod('GET')) {
            // Body parameters cannot change the selected branch while resolving a mutation target.
            $scope = $this->isGlobalScope($user) ? $request->session()->get(self::SESSION_BRANCH_KEY) : $user->branch_id;
        } else {
            $scope = $this->resolveEffectiveBranchId($request, $user);
        }

        return OtherRevenueService::query($scope === null ? null : (int) $scope)
            ->where('other_revenue_receipts.id', $id)->join('branches', 'branches.id', '=', 'other_revenue_receipts.branch_id')
            ->join('other_revenue_categories as categories', 'categories.id', '=', 'other_revenue_receipts.category_id')
            ->leftJoin('account_moves as entry', 'entry.id', '=', 'other_revenue_receipts.move_id')
            ->select('other_revenue_receipts.*', 'branches.name as branch_name', 'branches.is_active as branch_active',
                'entry.name as move_name', 'categories.is_external')->firstOrFail();
    }

    private function otherRevenueMutationBranch(Request $request, object $user, int $expected): int
    {
        $scope = $this->isGlobalScope($user) ? $request->session()->get(self::SESSION_BRANCH_KEY) : $user->branch_id;
        abort_unless($scope !== null && (int) $scope === $expected, 403, 'اختر الفرع الصحيح قبل الحفظ أو الترحيل.');

        return $expected;
    }

    public function invoiceRegister(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canViewInvoices($user), 403);
        $branch = $this->resolveEffectiveBranchId($request, $user);
        $filters = $request->validate([
            'invoice_q' => ['nullable', 'string', 'min:2', 'max:100'],
            'invoice_status' => ['nullable', 'in:'.implode(',', InvoiceRegister::STATES)],
            'invoice_cursor' => ['nullable', 'string', 'max:180'],
            'notice_status' => ['nullable', 'in:pending,approved,rejected'],
        ]);
        $filters = array_replace(['invoice_q' => '', 'invoice_status' => '', 'notice_status' => ''], array_filter($filters, fn ($value) => $value !== null));
        $gradeNames = $this->financeGradeNames($request, $user);
        $page = InvoiceRegister::cursorPage(
            InvoiceRegister::filter(InvoiceRegister::query($branch, $gradeNames), $branch, trim($filters['invoice_q']), $filters['invoice_status']),
            25, 'invoice_cursor', $filters['invoice_cursor'] ?? null,
        )->withQueryString()->fragment('invoice-register');

        return view('admin.invoice-register-page', $this->viewData($request, $user, 'finance', [
            'filters' => $filters, 'invoices' => $page, 'financeScopeGrades' => $gradeNames,
        ]));
    }

    public function showInvoice(Request $request, int $id): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canViewInvoices($user), 403);
        $invoice = $this->invoiceForAdmin($request, $user, $id);
        return view('admin.invoice-detail', $this->viewData($request, $user, 'finance', ['invoice' => $invoice]));
    }

    public function actOnInvoice(Request $request, int $id, string $action, AnnualInvoiceService $annual,
        StudentCreditService $credits, BankPaymentService $payments): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canViewInvoices($user), 403);
        $invoice = $this->invoiceForAdmin($request, $user, $id);
        $mayReplayCash = $action === 'payment' && $request->input('payment_channel') === 'cash' && is_string($request->input('request_key')) && Str::isUuid($request->input('request_key'))
            && ! $invoice->branch_required && ! $invoice->duplicate_review && ($user->role === 'super_admin' || in_array('invoices.manage', PermissionCatalog::permissionsForRole($user->role), true))
            && DB::table('payments')->where(['invoice_id' => $invoice->id, 'branch_id' => $invoice->branch_id, 'cash_request_key' => strtolower((string) $request->input('request_key'))])->exists();
        abort_unless(in_array($action, ['draft', 'post', 'append', 'credit', 'payment', 'discount'], true) && ($invoice->actions[$action === 'discount' ? 'draft' : $action] || $mayReplayCash),
            403, 'هذا الإجراء غير متاح لحالة الفاتورة أو صلاحيات الفرع أو الفترة الحالية.');
        $branch = (int) $invoice->branch_id;
        $actor = (int) $user->id;
        $return = redirect()->route('admin.invoices.show', ['id' => $id]);
        if ($action === 'discount') {
            $input = $request->validate(AnnualInvoiceService::discountRules());
            $annual->setDraftDiscount($branch, $id, $actor, $input);
            return $return->with('status_msg', 'تم حفظ قرار الخصم؛ راجع الصافي قبل ترحيل الفاتورة.');
        }
        if ($action === 'draft') {
            $raw = $request->validate(['items' => ['nullable', 'array', 'max:24']])['items'] ?? [];
            $request->merge(['items' => array_values(array_filter($raw, fn ($item) => ! is_array($item) || filled($item['label'] ?? null) || filled($item['amount'] ?? null)))]);
            $input = $request->validate(AnnualInvoiceService::itemRules());
            $annual->replaceDraftItems($branch, $id, $actor, $input['items']);
            return $return->with('status_msg', 'تم حفظ بنود المسودة.');
        }
        if ($action === 'post') {
            $annual->postDraft($branch, $id, $actor, $user->name);
            return $return->with('status_msg', 'تم ترحيل الفاتورة.');
        }
        if ($action === 'payment') {
            $input = $request->validate([
                'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
                'payment_channel' => ['required', 'in:cash,bankak,bank_transfer,cheque'],
                'reference_no' => ['nullable', 'required_unless:payment_channel,cash', 'string', 'max:64'],
                'request_key' => ['required', 'uuid'],
            ]);
            if ($input['payment_channel'] === 'cash') {
                unset($input['reference_no']);
            }
            $result = $payments->recordDirect($branch, $id, $input, $actor);
            if (isset($result['error'])) {
                return $return->with('error_msg', $result['error']);
            }
            return $return->with('status_msg', $result['message'] ?? ('تم إصدار سند القبض '.$result['receipt_number']));
        }
        $input = $request->validate([
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'reason' => ['required', 'string', 'max:255'], 'request_key' => ['required', 'uuid'],
            ...($action === 'append' ? ['label' => ['required', 'string', 'max:100']] : ['invoice_tax_amount' => ['nullable', 'decimal:0,2', 'min:0']]),
        ]);
        if ($action === 'append') {
            $annual->append($branch, $id, $actor, $input);
            return $return->with('status_msg', 'تم ترحيل البند الإضافي على نفس الفاتورة.');
        }
        $credits->issueNote($branch, $id, $input, $actor);
        return $return->with('status_msg', 'تم إصدار الإشعار الدائن؛ لم تُصرف أموال.');
    }

    private function canViewInvoices(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return ($user->branch_id !== null || $this->isGlobalScope($user))
            && ($role === 'super_admin' || in_array('invoices.view', PermissionCatalog::permissionsForRole($role), true));
    }

    private function invoiceForAdmin(Request $request, object $user, int $id): object
    {
        $scope = $this->resolveEffectiveBranchId($request, $user);
        // نطاق المحاسب بيتطبق على الفاتورة نفسها، ففاتورة برّا صفوفه بترجع 404.
        $invoice = InvoiceRegister::query($scope, $this->financeGradeNames($request, $user))->where('invoices.id', $id)->firstOrFail();
        return InvoiceRegister::detail($invoice, $user->role, PermissionCatalog::permissionsForRole($user->role), $scope !== null);
    }

    /**
     * أسماء صفوف نطاق المحاسب الشغّال (فرع / مرحلة / صف).
     * القائمة الفاضية معناها الحساب مش متقيد بصفوف.
     *
     * @return string[]
     */
    private function financeGradeNames(Request $request, object $user): array
    {
        $roles = app(\App\Services\StaffRoles::class);
        $activeRole = $roles->activeRole($user, $request->session()->get('admin_active_role'));

        return $roles->gradeNamesForScope($roles->financeScopeFor($user, $activeRole));
    }

    /** فلتر على معرّفات طلاب النطاق، أو null لو الحساب مش متقيد بصفوف. */
    private function scopedStudentIds(array $gradeNames): ?\Closure
    {
        if ($gradeNames === []) {
            return null;
        }

        return fn () => DB::table('students')->select('id')->whereIn('grade_level', $gradeNames);
    }

    public function analyzePaymentNoticeReceipt(Request $request, int $id, PaymentReceiptReviewService $reader): Response|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $notice = DB::table('payment_notices')->find($id);
        abort_unless($notice, 404);
        $branch = (int) $notice->branch_id;
        $this->assertBankBranch($request, $user, $branch);
        $analysis = $reader->analyze($branch, $id);

        return response()->view('admin.receipt-analysis', $this->viewData($request, $user, 'finance', [
            'analysis' => $analysis, 'noticeId' => $id,
        ]), $analysis['code'] ?? 200, ['Cache-Control' => 'private, no-store']);
    }

    public function paymentNoticeReceipt(Request $request, int $id): Response|StreamedResponse|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            abort(404, 'إشعار الدفع غير موجود.');
        }

        $this->assertBankBranch($request, $user, (int) $notice->branch_id);

        $path = $notice->receipt_image_path ?? null;
        if (!$path || !Storage::disk('local')->exists($path)) {
            abort(404, 'صورة الإيصال غير متوفرة لهذا الإشعار.');
        }

        return Storage::disk('local')->response($path);
    }

    public function approvePaymentNotice(Request $request, int $id, BankPaymentService $payments): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        if (!in_array($user->role, ['super_admin', 'finance_manager'], true) && !in_array('payments.reconcile', $perms, true)) {
            abort(403, 'غير مصرح لك باعتماد إشعارات الدفع.');
        }

        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return redirect('/admin/finance')->with('error_msg', 'إشعار الدفع غير موجود.');
        }

        $this->assertBankBranch($request, $user, (int) $notice->branch_id);

        $statementId = filter_var($request->input('statement_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($statementId === false) {
            return redirect('/admin/finance')->with('error_msg', 'راجع بند الكشف قبل تأكيد المطابقة.');
        }
        $input = $request->validate(['expected_student_credit' => ['bail', 'nullable', PaymentAmount::positiveRule()]]);
        $result = $payments->confirmNotice((int) $notice->branch_id, $id, $statementId, (int) $user->id,
            PaymentAmount::cents($input['expected_student_credit'] ?? null) ?? 0,
        );

        if (isset($result['error'])) {
            return redirect('/admin/finance')->with('error_msg', $result['error']);
        }

        return redirect('/admin/finance')->with('status_msg', "تم اعتماد الإشعار وإصدار سند القبض ({$result['receipt_number']}) بنجاح.");
    }

    public function confirmPaymentNoticeManually(Request $request, int $id): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless(in_array($user->role, ['super_admin', 'finance_manager'], true) && $this->canReconcile($user), 403);
        $notice = DB::table('payment_notices')->find($id);
        abort_unless($notice, 404);
        $this->assertBankBranch($request, $user, (int) $notice->branch_id);
        return redirect('/admin/finance#bank-notices')->with('error_msg', 'يبقى الإشعار معلّقاً ولا يصدر سند قبض قبل مطابقة بند كشف البنك.');
    }

    public function reconcileManualPayment(Request $request, int $id, BankPaymentService $payments): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canReconcile($user), 403);
        $statement = DB::table('bank_statements')->find($id);
        abort_unless($statement, 404);
        $this->assertBankBranch($request, $user, (int) $statement->branch_id);
        $input = $request->validate(['payment_id' => ['required', 'integer', 'min:1']]);
        $result = $payments->reconcileManualPayment((int) $statement->branch_id, $id, (int) $input['payment_id'], (int) $user->id);

        return isset($result['error']) ? redirect('/admin/finance')->with('error_msg', $result['error'])
            : redirect('/admin/finance')->with('status_msg', 'تم ربط بند الكشف بسند القبض الحالي دون ترحيل جديد.');
    }

    private function canReconcile(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return ($user->branch_id !== null || $this->isGlobalScope($user))
            && ($role === 'super_admin' || in_array('payments.reconcile', PermissionCatalog::permissionsForRole($role), true));
    }

    private function assertBankBranch(Request $request, object $user, int $target): void
    {
        abort_unless($this->canReconcile($user), 403);
        $branch = $this->resolveEffectiveBranchId($request, $user);
        abort_unless($branch !== null && $branch === $target, 403, 'اختر الفرع الذي يتبع له سجل المطابقة البنكية.');
    }

    public function rejectPaymentNotice(Request $request, int $id, BankPaymentService $payments): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        if (!in_array($user->role, ['super_admin', 'finance_manager'], true) && !in_array('payments.reconcile', $perms, true)) {
            abort(403, 'غير مصرح لك برفض إشعارات الدفع.');
        }

        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return redirect('/admin/finance')->with('error_msg', 'إشعار الدفع غير موجود.');
        }

        $this->assertBankBranch($request, $user, (int) $notice->branch_id);

        $input = $request->validate(['review_notes' => ['nullable', 'string', 'max:255']]);
        $result = $payments->rejectNotice((int) $notice->branch_id, $id, (int) $user->id, $input['review_notes'] ?? null);
        if (isset($result['error'])) {
            return redirect('/admin/finance')->with('error_msg', $result['error']);
        }

        return redirect('/admin/finance')->with('status_msg', 'تم رفض إشعار الدفع وتسجيل الملاحظة.');
    }

    public function hr(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $today = now()->toDateString();

        $employees = DB::table('employees')
            ->join('branches', 'employees.branch_id', '=', 'branches.id')
            ->when($branchId !== null, fn ($q) => $q->where('employees.branch_id', $branchId))
            ->select('employees.*', 'branches.name as branch_name')
            ->orderByDesc('employees.id')
            ->limit(60)
            ->get();

        $todayAttendances = DB::table('employee_attendances')
            ->join('employees', 'employee_attendances.employee_id', '=', 'employees.id')
            ->join('branches', 'employee_attendances.branch_id', '=', 'branches.id')
            ->when($branchId !== null, fn ($q) => $q->where('employee_attendances.branch_id', $branchId))
            ->whereDate('employee_attendances.attendance_date', $today)
            ->select(
                'employee_attendances.*',
                'employees.full_name as employee_name',
                'employees.employee_code',
                'employees.job_title',
                'branches.name as branch_name'
            )
            ->orderByDesc('employee_attendances.id')
            ->get();

        $attendanceSummary = [
            'today_date' => $today,
            'total_logs' => $todayAttendances->count(),
            'present' => $todayAttendances->where('status', 'present')->count(),
            'late' => $todayAttendances->where('status', 'late')->count(),
            'barcode_scans' => $todayAttendances->where('method', 'barcode')->count(),
        ];

        $assignableRoles = DB::table('erp_roles')
            ->where('scope', '!=', 'portal')
            ->orderBy('id')
            ->get(['code', 'display_name_ar']);

        $payrollRuns = DB::table('payroll_runs')
            ->join('branches', 'payroll_runs.branch_id', '=', 'branches.id')
            ->when($branchId !== null, fn ($q) => $q->where('payroll_runs.branch_id', $branchId))
            ->select('payroll_runs.*', 'branches.name as branch_name')
            ->orderByDesc('payroll_runs.id')
            ->limit(12)
            ->get();

        $latestPayrollItems = $payrollRuns->isEmpty()
            ? collect()
            : DB::table('payroll_items')
                ->join('employees', 'payroll_items.employee_id', '=', 'employees.id')
                ->select('payroll_items.*', 'employees.full_name', 'employees.employee_code')
                ->where('payroll_items.payroll_run_id', $payrollRuns->first()->id)
                ->orderBy('employees.full_name')
                ->limit(100)
                ->get();

        return view('admin.hr', $this->viewData($request, $user, 'hr', [
            'employees' => $employees,
            'todayAttendances' => $todayAttendances,
            'attendanceSummary' => $attendanceSummary,
            'assignableRoles' => $assignableRoles,
            'payrollRuns' => $payrollRuns,
            'latestPayrollItems' => $latestPayrollItems,
        ]));
    }

    public function courses(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'courses')) {
            return $deny;
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);

        $courses = DB::table('courses')
            ->join('branches', 'courses.branch_id', '=', 'branches.id')
            ->when($branchId !== null, fn ($q) => $q->where('courses.branch_id', $branchId))
            ->select('courses.*', 'branches.name as branch_name')
            ->orderByDesc('courses.id')
            ->get()
            ->map(function ($course) {
                $course->lessons_count = DB::table('lessons')->where('course_id', $course->id)->count();
                $course->pdfs_count = DB::table('course_materials')->where('course_id', $course->id)->count();
                return $course;
            });

        $lessons = DB::table('lessons')
            ->join('courses', 'lessons.course_id', '=', 'courses.id')
            ->when($branchId !== null, fn ($q) => $q->where('courses.branch_id', $branchId))
            ->select('lessons.*', 'courses.subject_name', 'courses.grade_level')
            ->orderByDesc('lessons.id')
            ->limit(30)
            ->get();

        $materials = DB::table('course_materials')
            ->join('courses', 'course_materials.course_id', '=', 'courses.id')
            ->join('branches', 'course_materials.branch_id', '=', 'branches.id')
            ->when($branchId !== null, fn ($q) => $q->where('course_materials.branch_id', $branchId))
            ->select('course_materials.*', 'courses.subject_name', 'branches.name as branch_name')
            ->orderByDesc('course_materials.id')
            ->limit(25)
            ->get();

        $aiGenerations = DB::table('ai_generations')
            ->leftJoin('courses', 'ai_generations.course_id', '=', 'courses.id')
            ->when($branchId !== null, fn ($q) => $q->where('ai_generations.branch_id', $branchId))
            ->select('ai_generations.*', 'courses.subject_name', 'courses.grade_level')
            ->orderByDesc('ai_generations.id')
            ->limit(25)
            ->get();

        $visualAssets = collect();
        if (Schema::hasTable('lesson_visual_assets')) {
            $visualAssets = DB::table('lesson_visual_assets')
                ->leftJoin('courses', 'lesson_visual_assets.course_id', '=', 'courses.id')
                ->leftJoin('lessons', 'lesson_visual_assets.lesson_id', '=', 'lessons.id')
                ->when($branchId !== null, fn ($q) => $q->where('lesson_visual_assets.branch_id', $branchId))
                ->where('lesson_visual_assets.status', 'approved')
                ->select(
                    'lesson_visual_assets.*',
                    'courses.subject_name',
                    'courses.grade_level',
                    'lessons.title as lesson_title'
                )
                ->orderByDesc('lesson_visual_assets.id')
                ->limit(25)
                ->get();
        }

        $visualPacks = app(SudaneseVisualPackService::class)->listPacks();

        return view('admin.courses', $this->viewData($request, $user, 'courses', [
            'courses' => $courses,
            'lessons' => $lessons,
            'materials' => $materials,
            'aiGenerations' => $aiGenerations,
            'visualAssets' => $visualAssets,
            'visualPacks' => $visualPacks,
        ]));
    }

    public function importVisualPack(Request $request, SudaneseVisualPackService $packs): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'courses')) {
            return $deny;
        }
        $addons = PermissionCatalog::addonFeatures();
        if (empty($addons['ai_visual_studio'])) {
            return redirect('/admin/courses')->with('error_msg', 'ميزة الاستوديو البصري الذكي غير مفعلة في باقة المؤسسة.');
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'pack_key' => ['required', 'string'],
        ]);

        try {
            $res = $packs->importPackToCourse((int) $validated['course_id'], $validated['pack_key'], (int) $user->id);
            return redirect('/admin/courses')->with('status_msg', "تم استيراد {$res['imported']} من المرئيات التفاعلية للمنهج السوداني بنجاح (بدون استهلاك رصيد AI).");
        } catch (Throwable $e) {
            return redirect('/admin/courses')->with('error_msg', $e->getMessage());
        }
    }

    public function reports(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'reports')) {
            return $deny;
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $summary = $this->buildAggregatedReportSummary($branchId);

        $cachedInsight = null;
        if (Schema::hasTable('ai_report_insight_caches')) {
            $cachedRow = DB::table('ai_report_insight_caches')
                ->where('branch_id', $branchId ?? 0)
                ->where('role_code', $user->role)
                ->orderByDesc('id')
                ->first();
            if ($cachedRow && !empty($cachedRow->payload_json)) {
                $cachedInsight = json_decode($cachedRow->payload_json, true);
            }
        }

        $advisorResult = $request->session()->get('ai_advisor_result') ?? $cachedInsight;

        return view('admin.reports', $this->viewData($request, $user, 'reports', [
            'summary' => $summary,
            'advisorResult' => $advisorResult,
            'canReadFinancialLedger' => $this->canReadFinancialLedger($user),
            'otherRevenueTotals' => $this->canRecordOtherRevenue($user) && in_array('reports.view', PermissionCatalog::permissionsForRole($user->role), true)
                ? OtherRevenueService::totals($branchId) : null,
        ]));
    }

    public function runAiAdvisor(Request $request, GeminiProxyService $gemini): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $addons = PermissionCatalog::addonFeatures();
        if (empty($addons['ai_assistant'])) {
            return redirect('/admin/reports')->with('error_msg', 'ميزة المساعد الذكي (ai_assistant) غير مفعلة لهذه المؤسسة.');
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $summary = $this->buildAggregatedReportSummary($branchId);

        // Zero-PII anonymized payload for AI Advisor
        $anonymizedKpis = [
            'scope' => $branchId ? "branch_{$branchId}" : 'all_branches',
            'role' => $user->role,
            'financial' => $summary['financial_by_currency'],
            'pending_notices' => $summary['pending_notices'],
            'academic' => $summary['academic'],
            'hr' => $summary['hr'],
        ];

        $apiKey = (string) config('services.gemini.api_key');
        if ($apiKey === '') {
            $fallback = [
                'summary_ar' => 'ملخص إرشادي محلي (مفتاح Gemini API غير مهيأ على الخادم حالياً):',
                'highlights' => [
                    "نسبة التحصيل الإجمالية: {$summary['academic']['active_students']} طالب نشط، وعدد إشعارات بنكك المعلقة: {$summary['pending_notices']}.",
                    "متوسط درجات الامتحانات المسجلة: {$summary['academic']['average_score_percent']}%.",
                    "نسبة حضور الموظفين اليوم: {$summary['hr']['today_present']} من أصل {$summary['hr']['active_employees']} موظف نشط.",
                ],
                'source' => 'local_fallback',
                'generated_at' => now()->toDateTimeString(),
            ];

            $this->storeAiAdvisorCache($branchId, $user->role, $anonymizedKpis, $fallback, 'local_fallback');

            return redirect('/admin/reports')
                ->with('ai_advisor_result', $fallback)
                ->with('status_msg', 'تم توليد ملخص إرشادي محلي (بدون استدعاء خارجي لعدم تهيئة مفتاح AI).');
        }

        try {
            $response = $gemini->generateReportInsights($user->role, $anonymizedKpis);
            $payload = is_array($response['payload'] ?? null) ? $response['payload'] : $response;

            $result = [
                'headline_ar' => $payload['headline_ar'] ?? $payload['summary_ar'] ?? $payload['summary'] ?? $payload['title'] ?? 'تم تحليل المؤشرات بنجاح.',
                'health_status' => $payload['health_status'] ?? 'attention',
                'alerts' => is_array($payload['alerts'] ?? null) ? $payload['alerts'] : [],
                'quick_wins_ar' => is_array($payload['quick_wins_ar'] ?? null)
                    ? $payload['quick_wins_ar']
                    : (is_array($payload['key_points'] ?? null) ? $payload['key_points'] : ($payload['recommendations'] ?? [])),
                'source' => $response['model'] ?? 'gemini_ai',
                'generated_at' => now()->toDateTimeString(),
            ];

            $this->storeAiAdvisorCache($branchId, $user->role, $anonymizedKpis, $result, (string) ($response['model'] ?? config('services.gemini.model', 'gemini')));

            return redirect('/admin/reports')
                ->with('ai_advisor_result', $result)
                ->with('status_msg', 'تم توليد توصيات مستشار الأداء الذكي بنجاح.');
        } catch (Throwable $e) {
            return redirect('/admin/reports')->with('error_msg', 'تعذر الاتصال بمستشار الذكاء الاصطناعي: ' . $e->getMessage());
        }
    }

    private function storeAiAdvisorCache(?int $branchId, string $roleCode, array $anonymizedKpis, array $payload, string $modelName): void
    {
        if (!Schema::hasTable('ai_report_insight_caches')) {
            return;
        }

        $kpiHash = hash('sha256', (string) json_encode($anonymizedKpis, JSON_UNESCAPED_UNICODE));
        $now = now();

        DB::table('ai_report_insight_caches')->updateOrInsert(
            [
                'branch_id' => $branchId ?? 0,
                'role_code' => $roleCode,
                'period_key' => $now->format('Y-m-d'),
                'kpi_hash' => $kpiHash,
            ],
            [
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'model_name' => $modelName !== '' ? $modelName : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    public function staffRoles(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        PermissionCatalog::ensureDefaultsSeeded();

        $roles = app(\App\Services\StaffRoles::class);
        $isGlobal = $this->isGlobalScope($user);
        $branches = DB::table('branches')
            ->when(! $isGlobal && $user->branch_id !== null, fn ($q) => $q->where('id', $user->branch_id))
            ->orderBy('id')
            ->get(['id', 'name']);

        $branchId = (int) ($request->input('branch_id') ?? $user->branch_id ?? ($branches->first()->id ?? 0));
        $canAssign = $isGlobal || $roles->canAssign($user, $branchId ?: null, 'exam_office');
        abort_unless($canAssign, 403, 'شاشة الأدوار متاحة للمدير العام أو مدير الفرع.');

        $staff = DB::table('users')
            ->when($branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->whereNotIn('role', ['student', 'guardian'])
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'branch_id']);

        $assignments = DB::table('staff_role_assignments as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereNull('a.revoked_at')
            ->when($branchId > 0, fn ($q) => $q->where('a.branch_id', $branchId))
            ->orderByDesc('a.id')
            ->get(['a.id', 'a.user_id', 'a.role_code', 'a.scope_type', 'a.branch_id', 'a.note', 'a.created_at', 'u.name as user_name', 'b.name as branch_name']);

        $scopeLabels = [];
        $scopeRows = DB::table('staff_role_assignment_scopes as s')
            ->leftJoin('academic_stages as st', 'st.id', '=', 's.stage_id')
            ->leftJoin('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->whereIn('s.assignment_id', $assignments->pluck('id')->all() ?: [0])
            ->get(['s.assignment_id', 'st.name as stage_name', 'g.name as grade_name']);
        foreach ($scopeRows as $row) {
            $label = $row->stage_name ?? $row->grade_name;
            if ($label !== null) {
                $scopeLabels[(int) $row->assignment_id][] = (string) $label;
            }
        }

        return view('admin.staff-roles', $this->viewData($request, $user, 'institution', [
            'branches' => $branches,
            'branchId' => $branchId,
            'staff' => $staff,
            'assignments' => $assignments,
            'scopeLabels' => $scopeLabels,
            'coverage' => $roles->coverage($branchId ?: null),
            'roleOptions' => DB::table('erp_roles')->where('scope', '!=', 'portal')->orderBy('id')->get(['code', 'display_name_ar']),
            'coreRoles' => \App\Services\StaffRoles::CORE_ROLES,
            'scopeTypes' => \App\Services\StaffRoles::SCOPE_TYPES,
            'stages' => DB::table('academic_stages')->orderBy('id')->get(['id', 'name']),
            'grades' => DB::table('grade_levels')->orderBy('id')->limit(300)->get(['id', 'name']),
            'canAssign' => $canAssign,
        ]));
    }

    public function institution(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'institution')) {
            return $deny;
        }

        PermissionCatalog::ensureDefaultsSeeded();
        $roles = DB::table('erp_roles')->orderBy('id')->get()->map(function ($role) {
            $role->permissions_list = json_decode($role->permissions, true) ?? [];
            return $role;
        });

        return view('admin.institution', $this->viewData($request, $user, 'institution', [
            'roles' => $roles,
            'allPermissions' => PermissionCatalog::ALL_PERMISSIONS,
            'coreFeatures' => PermissionCatalog::CORE_FEATURES,
        ]));
    }

    public function invoicePrintContact(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $branchId = $this->invoicePrintBranch($request, $user);
        $profile = InvoicePrintMetadata::decode(DB::table('invoice_print_contacts')
            ->where('scope', InvoicePrintMetadata::scope($branchId))->value('profile'));

        return view('admin.invoice-print-contact', $this->viewData($request, $user, 'institution', [
            'printBranchId' => $branchId,
            'profile' => $profile,
        ]));
    }

    public function updateInvoicePrintContact(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $branchId = $this->invoicePrintBranch($request, $user, saving: true);
        $fields = $request->validate([
            'address' => ['nullable', 'string', 'max:255'],
            'phones' => ['nullable', 'string', 'max:160'],
            'social_links' => ['nullable', 'string', 'max:670'],
        ]);
        $profile = InvoicePrintMetadata::fromForm($fields);
        DB::table('invoice_print_contacts')->upsert([[
            'scope' => InvoicePrintMetadata::scope($branchId),
            'branch_id' => $branchId,
            'profile' => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]], ['scope'], ['profile', 'updated_at']);
        AuditLogger::logAction($request, 'invoice_print_contact_updated', 'invoice_print_contact', $branchId,
            ['scope' => InvoicePrintMetadata::scope($branchId)], $branchId,
            ['id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'branch_id' => $user->branch_id]);

        // Keep the browser's HTTPS origin when TLS ends at the proxy.
        $request->session()->flash('status_msg', 'تم حفظ بيانات التواصل التي تظهر على الفواتير.');

        return new RedirectResponse(route('admin.invoice-print-contact', ['print_branch_id' => $branchId], absolute: false));
    }

    private function invoicePrintBranch(Request $request, object $user, bool $saving = false): ?int
    {
        abort_unless($user->role === 'super_admin', 403);
        $values = $request->validate([
            'print_branch_id' => [$saving ? 'present' : 'sometimes', 'nullable', 'integer', 'exists:branches,id'],
        ]);
        $selected = $values['print_branch_id'] ?? null;
        if (! $request->has('print_branch_id') && ! $saving) {
            $selected = $user->branch_id;
        }
        if ($selected === null) {
            abort_unless($this->isGlobalScope($user), 403);

            return null;
        }
        $this->assertBranchAccess($user, (int) $selected);

        return (int) $selected;
    }

    public function updateRole(Request $request, string $code): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        if ($user->role !== 'super_admin') {
            abort(403, 'تعديل صلاحيات الأدوار متاح للمدير العام (super_admin) فقط.');
        }

        $role = DB::table('erp_roles')->where('code', $code)->first();
        if (!$role) {
            return redirect('/admin/institution')->with('error_msg', 'الدور المطلوب غير موجود.');
        }

        $submitted = (array) $request->input('permissions', []);
        $validPermissions = array_values(array_intersect(PermissionCatalog::ALL_PERMISSIONS, $submitted));

        DB::table('erp_roles')->where('code', $code)->update([
            'permissions' => json_encode($validPermissions),
            'updated_at' => now(),
        ]);

        PermissionCatalog::clearCache();

        DB::table('audit_logs')->insert([
            'branch_id' => null,
            'user_id' => $user->id,
            'action' => 'role_permissions_updated',
            'entity_type' => 'erp_role',
            'entity_id' => $role->id,
            'payload' => json_encode(['role' => $code, 'permissions' => $validPermissions], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return redirect('/admin/institution')->with('status_msg', "تم تحديث صلاحيات دور ({$role->display_name_ar}) بنجاح.");
    }

    private function resolveAdminUser(Request $request): ?object
    {
        $userId = $request->session()->get(self::SESSION_USER_KEY);
        if (!$userId) {
            return null;
        }

        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user || in_array($user->role, self::PORTAL_ROLES, true)) {
            $request->session()->forget([self::SESSION_USER_KEY, self::SESSION_BRANCH_KEY]);
            return null;
        }

        return $user;
    }

    private function isGlobalScope(object $user): bool
    {
        return in_array($user->role, ['super_admin', 'finance_manager'], true) && $user->branch_id === null;
    }

    /**
     * الدور الشغّال في الجلسة. بوابات المالية بتتبعه عشان الشاشات تتبع الإسناد
     * الشغّال مش الدور الأساسي: موظف عنده إسناد محاسب وبدّل ليه بيدخل المالية،
     * واللي ما عندوش إسناد ما بيوصلهاش لأن التبديل نفسه مرفوض.
     */
    private function activeStaffRole(object $user): string
    {
        $request = request();
        $requested = $request->hasSession() ? $request->session()->get('admin_active_role') : null;

        return app(\App\Services\StaffRoles::class)->activeRole($user, $requested);
    }

    private function resolveEffectiveBranchId(Request $request, object $user): ?int
    {
        if (!$this->isGlobalScope($user) && $user->branch_id !== null) {
            return (int) $user->branch_id;
        }

        if ($request->has('branch_id')) {
            $param = $request->input('branch_id');
            if ($param === '' || $param === 'all' || $param === null) {
                $request->session()->forget(self::SESSION_BRANCH_KEY);
                return null;
            }
            $id = (int) $param;
            $request->session()->put(self::SESSION_BRANCH_KEY, $id);
            return $id;
        }

        $sessionBranch = $request->session()->get(self::SESSION_BRANCH_KEY);
        return $sessionBranch ? (int) $sessionBranch : null;
    }

    private function assertBranchAccess(object $user, int $targetBranchId): void
    {
        if (!$this->isGlobalScope($user) && $user->branch_id !== null && (int) $user->branch_id !== $targetBranchId) {
            abort(403, 'غير مصرح لك بالوصول إلى بيانات فرع آخر (عزل الأفرع مفعّل).');
        }
    }

    private function viewData(Request $request, object $user, string $activeNav, array $extra = []): array
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $isGlobal = $this->isGlobalScope($user);
        $selectedBranchId = $this->resolveEffectiveBranchId($request, $user);

        $branches = DB::table('branches')
            ->when(!$isGlobal && $user->branch_id !== null, fn ($q) => $q->where('id', $user->branch_id))
            ->orderBy('id')
            ->get();

        $selectedBranchName = $selectedBranchId !== null
            ? (string) ($branches->firstWhere('id', $selectedBranchId)?->name ?? "فرع #{$selectedBranchId}")
            : 'جميع الأفرع';

        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        $addons = PermissionCatalog::addonFeatures();

        return array_merge([
            'adminUser' => $user,
            'activeRole' => $activeRole,
            'switchableRoles' => app(\App\Services\StaffRoles::class)->switchableRoles($user),
            'permissions' => $perms,
            'navVisibility' => $this->navVisibility($perms, $addons) + ['staff_roles' => $isGlobal || app(\App\Services\StaffRoles::class)->canAssign($user, $selectedBranchId ?? ($user->branch_id !== null ? (int) $user->branch_id : null), 'exam_office'), 'academic_enrollment' => count(array_filter($this->academicAccess($user))) > 0, 'academic_schedule' => app(AcademicSchedule::class)->canAdmin($user), 'academic_results' => app(ExamRounds::class)->canManage($user), 'supervisor_sections' => app(\App\Services\Academics\SupervisorScope::class)->canAssign($user), 'academic_learning' => app(LearningClassroom::class)->canLog($user), 'academic_cover' => app(TeacherCover::class)->canAdmin($user), 'attendance_duty' => $user->role === 'academic_supervisor' && in_array('attendance.manage', $perms, true)],
            'roleMeta' => $this->roleMeta($activeRole),
            'isGlobal' => $isGlobal,
            'switcherBranches' => $branches,
            'selectedBranchId' => $selectedBranchId,
            'selectedBranchName' => $selectedBranchName,
            'institution' => DB::table('institution_settings')->first(),
            'addons' => $addons,
            'activeNav' => $activeNav,
        ], $extra);
    }

    private function navVisibility(array $permissions, array $addons): array
    {
        $has = fn (string ...$keys) => count(array_intersect($keys, $permissions)) > 0;

        return [
            'overview' => true,
            'branches' => $has('branches.view', 'branches.manage', 'students.view', 'students.admit', 'students.transfer'),
            'admissions' => $has('students.admit'),
            'finance' => $has('invoices.view', 'invoices.manage', 'payments.reconcile', 'fees.manage', 'fiscal.close'),
            'hr' => !empty($addons['hr_payroll']) && $has('hr.manage', 'hr.attendance', 'payroll.manage'),
            'courses' => (!empty($addons['courses']) && $has('courses.manage')) || (!empty($addons['ai_assistant']) && $has('ai.use')),
            'reports' => $has('reports.view', 'reports.ai_advisor'),
            'audit_logs' => $has('reports.view', 'setup.manage'),
            'institution' => $has('setup.manage'),
        ];
    }

    private function denyUnlessSection(Request $request, object $user, string $section): ?RedirectResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        $addons = PermissionCatalog::addonFeatures();
        $vis = $this->navVisibility($perms, $addons);

        if (empty($vis[$section])) {
            return redirect('/admin')->with('error_msg', 'ليست لديك صلاحية الوصول إلى هذا القسم.');
        }

        return null;
    }

    /** تبديل الواجهة الشغّالة من غير تسجيل خروج. */
    public function switchActiveRole(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $data = $request->validate(['role' => ['required', 'string', 'max:48']]);
        $roles = app(\App\Services\StaffRoles::class);
        $held = array_keys($roles->switchableRoles($user));
        if (! in_array($data['role'], $held, true)) {
            return redirect()->back()->with('error_msg', 'الدور المطلوب غير مسند لهذا الحساب.');
        }
        $request->session()->put('admin_active_role', $data['role']);
        AuditLogger::logAction($request, 'active_role_switched', 'user', (int) $user->id, [
            'active_role' => $data['role'],
        ], $user->branch_id !== null ? (int) $user->branch_id : null, [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'role' => $data['role'],
            'branch_id' => $user->branch_id !== null ? (int) $user->branch_id : null,
        ]);

        return redirect()->back();
    }

    private function roleMeta(string $role): array
    {
        return match ($role) {
            'super_admin' => [
                'title' => 'لوحة الإدارة التنفيذية الشاملة',
                'subtitle' => 'متابعة جميع الأفرع، المالية، الموارد البشرية، المناهج، الصلاحيات، وسجل التدقيق.',
            ],
            'branch_director' => [
                'title' => 'مساحة عمل مدير الفرع',
                'subtitle' => 'إشراف كامل على فرعك: الطلاب، الأقساط، الكادر، التقارير، وسير العملية التعليمية.',
            ],
            'vice_principal' => [
                'title' => 'مساحة عمل الوكيل الإداري والأكاديمي',
                'subtitle' => 'متابعة شؤون الطلاب والانضباط والتقارير اليومية في الفرع.',
            ],
            'finance_manager' => [
                'title' => 'مساحة عمل المدير المالي',
                'subtitle' => 'مراقبة التحصيل، إشعارات بنكك، الفواتير، الرواتب، والتقارير المالية عبر الأفرع.',
            ],
            'accountant' => [
                'title' => 'مساحة عمل المحاسب',
                'subtitle' => 'إصدار الفواتير، مراجعة صور إيصالات بنكك، والمطابقة البنكية.',
            ],
            'hr_officer' => [
                'title' => 'مساحة عمل الموارد البشرية',
                'subtitle' => 'إدارة الموظفين، حضور الباركود اليومي، وكشوف الرواتب.',
            ],
            'admissions' => [
                'title' => 'مساحة عمل القبول والتسجيل',
                'subtitle' => 'تسجيل الطلاب الجدد، ربط الإخوة، وتفعيل حسابات بوابة الأسرة والطالب.',
            ],
            'academic_supervisor' => [
                'title' => 'مساحة عمل الإشراف الأكاديمي',
                'subtitle' => 'الإشراف على المقررات، الدروس، المساعد التعليمي الذكي، وتقارير التحصيل.',
            ],
            'teacher' => [
                'title' => 'مساحة عمل المعلم',
                'subtitle' => 'إدارة المقررات، ملفات PDF، المحتوى التفاعلي، والبطاقات والملخصات الذكية.',
            ],
            'exam_office' => [
                'title' => 'مساحة عمل مكتب الامتحانات',
                'subtitle' => 'متابعة الامتحانات، الدرجات، والشهادات الأكاديمية.',
            ],
            'storekeeper' => [
                'title' => 'مساحة عمل أمين المخزن',
                'subtitle' => 'إدارة المستلزمات الدراسية والعهد المدرسية.',
            ],
            default => [
                'title' => 'لوحة العمل',
                'subtitle' => 'البيانات والأدوات المخصصة لصلاحيات حسابك.',
            ],
        };
    }

    private function getAiUsageSummary(string $usageMonth): array
    {
        $settings = DB::table('institution_settings')->first();
        $hasPool = Schema::hasColumn('ai_monthly_usages', 'pool');

        $query = DB::table('ai_monthly_usages')->where('usage_month', $usageMonth);
        if ($hasPool) {
            $requestsUsed = (int) (clone $query)->sum('requests_used');
            $tokensUsed = (int) (clone $query)->sum('tokens_used');
        } else {
            $row = $query->first();
            $requestsUsed = (int) ($row->requests_used ?? 0);
            $tokensUsed = (int) ($row->tokens_used ?? 0);
        }

        return [
            'month' => $usageMonth,
            'requests_used' => $requestsUsed,
            'requests_limit' => (int) ($settings?->ai_monthly_request_limit ?? 100),
            'tokens_used' => $tokensUsed,
            'tokens_limit' => (int) ($settings?->ai_monthly_token_limit ?? 250000),
        ];
    }

    private function buildAggregatedReportSummary(?int $branchId): array
    {
        $financialByCurrency = app(\App\Services\Accounting\FinancialPeriodFigures::class)->build($branchId, null, now()->toDateString())['currencies'];

        $pendingNotices = DB::table('payment_notices')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'pending')
            ->count();

        $activeStudents = DB::table('students')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'active')
            ->count();

        $studentAttPresent = DB::table('attendances')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'present')
            ->count();

        $studentAttAbsent = DB::table('attendances')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'absent')
            ->count();

        $examsCount = DB::table('exams')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        $avgScore = DB::table('exam_grades')
            ->join('exams', 'exam_grades.exam_id', '=', 'exams.id')
            ->when($branchId !== null, fn ($q) => $q->where('exam_grades.branch_id', $branchId))
            ->selectRaw('COALESCE(AVG(CASE WHEN exams.max_score > 0 THEN (exam_grades.score / exams.max_score) * 100 ELSE 0 END), 0) as avg_pct')
            ->value('avg_pct');

        $activeEmployees = DB::table('employees')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'active')
            ->count();

        $monthlyBasicPayroll = (float) DB::table('employees')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'active')
            ->sum('basic_salary');

        $todayPresent = DB::table('employee_attendances')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->whereDate('attendance_date', now()->toDateString())
            ->whereIn('status', ['present', 'late'])
            ->count();

        return [
            'financial_by_currency' => $financialByCurrency,
            'pending_notices' => $pendingNotices,
            'academic' => [
                'active_students' => $activeStudents,
                'attendance_present' => $studentAttPresent,
                'attendance_absent' => $studentAttAbsent,
                'exams_count' => $examsCount,
                'average_score_percent' => round((float) $avgScore, 1),
            ],
            'hr' => [
                'active_employees' => $activeEmployees,
                'monthly_basic_payroll' => round($monthlyBasicPayroll, 2),
                'today_present' => $todayPresent,
            ],
        ];
    }

    public function auditLogs(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (!$user) {
            return redirect('/admin/login');
        }

        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));
        $perms = PermissionCatalog::permissionsForRole($activeRole);
        if (!in_array('reports.view', $perms, true) && !in_array('setup.manage', $perms, true)) {
            return redirect('/admin')->with('error_msg', 'ليست لديك صلاحية عرض سجل المراجعة والتدقيق.');
        }

        $branchId = $this->resolveEffectiveBranchId($request, $user);

        $query = DB::table('audit_logs')
            ->leftJoin('branches', 'audit_logs.branch_id', '=', 'branches.id')
            ->leftJoin('users', 'audit_logs.user_id', '=', 'users.id');

        $hasActorName = Schema::hasColumn('audit_logs', 'actor_name');
        $hasActorRole = Schema::hasColumn('audit_logs', 'actor_role');
        $hasIp = Schema::hasColumn('audit_logs', 'ip_address');

        $select = [
            'audit_logs.id',
            'audit_logs.branch_id',
            'branches.name as branch_name',
            'audit_logs.user_id',
            'users.name as user_name',
            'users.email as user_email',
            'users.role as user_role',
            'audit_logs.action',
            'audit_logs.entity_type',
            'audit_logs.entity_id',
            'audit_logs.payload',
            'audit_logs.created_at',
        ];
        if ($hasActorName) {
            $select[] = 'audit_logs.actor_name';
        }
        if ($hasActorRole) {
            $select[] = 'audit_logs.actor_role';
        }
        if ($hasIp) {
            $select[] = 'audit_logs.ip_address';
        }

        $query->select($select);

        if ($branchId !== null) {
            $query->where('audit_logs.branch_id', $branchId);
        }
        if ($request->filled('entity_type')) {
            $query->where('audit_logs.entity_type', trim((string) $request->input('entity_type')));
        }
        if ($request->filled('from_date')) {
            $query->whereDate('audit_logs.created_at', '>=', (string) $request->input('from_date'));
        }
        if ($request->filled('to_date')) {
            $query->whereDate('audit_logs.created_at', '<=', (string) $request->input('to_date'));
        }
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term, $hasActorName) {
                $q->where('audit_logs.action', 'like', $term)
                    ->orWhere('audit_logs.entity_type', 'like', $term)
                    ->orWhere('users.name', 'like', $term)
                    ->orWhere('users.email', 'like', $term);
                if ($hasActorName) {
                    $q->orWhere('audit_logs.actor_name', 'like', $term);
                }
            });
        }

        $logs = $query->orderByDesc('audit_logs.id')->paginate(50)->withQueryString();

        return view('admin.audit_logs', $this->viewData($request, $user, 'audit_logs', [
            'logs' => $logs,
            'filters' => $request->only(['search', 'entity_type', 'from_date', 'to_date']),
        ]));
    }
}
