<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\StudentAdmissionController;
use App\Services\Accounting\AnnualInvoiceService;
use App\Services\Admissions\GuardianDirectory;
use App\Services\Admissions\SiblingPresence;
use App\Services\Admissions\StudentRegistration;
use App\Services\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

trait AdminAdmissions
{
    public function admissions(Request $request): View|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $this->requireAdmission($user);
        $scope = $this->resolveEffectiveBranchId($request, $user);
        $branchRows = DB::table('branches')->where('is_active', true)
            ->when($user->branch_id, fn ($q) => $q->where('id', $user->branch_id))->orderBy('name')->get(['id', 'name']);
        $allowed = $branchRows->pluck('id')->all();
        $grades = DB::table('grade_levels')->where('is_active', true)->whereIn('branch_id', $allowed)->orderBy('sort_order')->get(['branch_id', 'name']);
        $today = \App\Services\Academics\Enrollment::today();
        $academicSections = DB::table('academic_sections as s')->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')
            ->join('academic_active_years as a', 'a.branch_year_id', '=', 'y.id')->join('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->whereIn('y.branch_id', $allowed)->where(['s.archived' => false, 'g.is_active' => true])->whereDate('y.starts_on', '<=', $today)->whereDate('y.ends_on', '>=', $today)
            ->orderBy('s.name')->get(['s.id', 's.name', 'y.branch_id', 'g.name as grade']);
        $reviews = DB::table('student_guardian_links as l')->join('students as s', 's.id', '=', 'l.student_id')
            ->join('guardians as g', 'g.id', '=', 'l.guardian_id')->join('branches as b', 'b.id', '=', 's.branch_id')
            ->where('l.relationship', 'legacy')->where('l.verified', false)->whereIn('s.branch_id', $allowed)
            ->when($scope, fn ($q) => $q->where('s.branch_id', $scope))->orderBy('s.id')->limit(25)
            ->get(['s.id', 's.branch_id', 's.full_name as student_name', 'b.name as branch_name', 'g.full_name as guardian_name']);
        return view('admin.admissions', $this->viewData($request, $user, 'admissions', compact('branchRows', 'grades', 'reviews', 'academicSections')));
    }

    public function admissionSearch(Request $request, StudentAdmissionController $api, GuardianDirectory $directory): JsonResponse
    {
        $this->requireAdmission($this->resolveAdminUser($request));
        $this->limitAdmissionReads($request);
        $this->asAdmissionApi($request);
        return $api->guardianSearch($request, $directory);
    }

    public function admissionSiblingPreview(Request $request, StudentAdmissionController $api, GuardianDirectory $directory, SiblingPresence $siblings): JsonResponse
    {
        $this->requireAdmission($this->resolveAdminUser($request));
        $this->limitAdmissionReads($request);
        $this->asAdmissionApi($request);
        return $api->siblingPreview($request, $directory, $siblings);
    }

    public function storeAdmission(Request $request, StudentRegistration $registration): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $this->requireAdmission($user);
        $request->attributes->set('audit_logged', true);
        $input = $request->validate(StudentRegistration::rules());
        $branch = (int) $input['branch_id'];
        $this->assertBranchAccess($user, $branch);
        abort_unless(DB::table('branches')->where(['id' => $branch, 'is_active' => true])->exists(), 422);
        $result = $registration->register($input, (int) $user->id);
        return redirect()->route('admin.admissions')->with('registered_student', $result)
            ->with('status_msg', ($result['created'] ? 'تم تسجيل الطالب: ' : 'الطالب مسجّل بالفعل: ').$result['academic_code']);
    }

    public function reviewAdmissionParent(Request $request, int $id, StudentRegistration $registration): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $this->requireAdmission($user);
        $request->attributes->set('audit_logged', true);
        $input = $request->validate(['relationship' => ['required', 'in:father,mother']]);
        $student = DB::table('students')->find($id);
        abort_unless($student, 404);
        $this->assertBranchAccess($user, (int) $student->branch_id);
        $registration->verifyLegacy($id, (int) $student->branch_id, (int) $user->id, $input['relationship']);
        return redirect()->route('admin.admissions')->with('status_msg', 'تم تأكيد الصلة دون تعديل صلاحيات البوابة.');
    }

    public function findStudentForDraft(Request $request): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) { return redirect('/admin/login'); }
        abort_unless($this->canViewInvoices($user) && in_array('invoices.manage', PermissionCatalog::permissionsForRole($user->role), true), 403);
        $request->attributes->set('audit_logged', true);
        $code = $request->validate(['academic_code' => ['required', 'string', 'max:32']])['academic_code'];
        $scope = $this->resolveEffectiveBranchId($request, $user);
        $record = DB::table('students')->where('academic_code', strtoupper(trim($code)))
            ->when($scope, fn ($q) => $q->where('branch_id', $scope))->where('status', 'active')->first(['id']);
        if (! $record) { throw ValidationException::withMessages(['academic_code' => 'لم نجد طالباً نشطاً بهذا الرمز في نطاق الفرع الحالي.']); }
        return redirect()->route('admin.invoices.new', ['student' => $record->id]);
    }

    public function newAdmissionInvoice(Request $request, int $student): View|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) { return redirect('/admin/login'); }
        $record = $this->studentForInvoice($user, $student);
        return view('admin.invoice-create-draft', $this->viewData($request, $user, 'finance', ['student' => $record]));
    }

    public function storeAdmissionInvoice(Request $request, int $student, InvoiceController $api, AnnualInvoiceService $annual): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) { return redirect('/admin/login'); }
        $record = $this->studentForInvoice($user, $student);
        $request->merge(['student_id' => $record->id, 'branch_id' => $record->branch_id, 'draft' => true]);
        $this->asAdmissionApi($request);
        $result = $api->store($request, $annual);
        abort_if($result->getStatusCode() >= 400, $result->getStatusCode());
        return redirect()->route('admin.invoices.show', ['id' => $result->getData()->id, 'branch_id' => $record->branch_id]);
    }

    private function studentForInvoice(object $user, int $student): object
    {
        abort_unless($this->canViewInvoices($user) && in_array('invoices.manage', PermissionCatalog::permissionsForRole($user->role), true), 403);
        $record = DB::table('students')->where('id', $student)->first();
        abort_unless($record, 404);
        $this->assertBranchAccess($user, (int) $record->branch_id);
        return $record;
    }

    private function requireAdmission(?object $user): void
    {
        abort_unless($user && ($user->branch_id !== null || $user->role === 'super_admin')
            && in_array('students.admit', PermissionCatalog::permissionsForRole($user->role), true), $user ? 403 : 401);
    }

    private function limitAdmissionReads(Request $request): void
    {
        // Do not write a row to SQLite for every search keystroke. The default deployment is a single application node.
        $store = Cache::store(app()->runningUnitTests() ? 'array' : 'file');
        $limit = new RateLimiter($store);
        $actor = (int) $request->session()->get(self::SESSION_USER_KEY);
        $key = 'guardian-search:'.hash('sha256', DB::connection()->getDatabaseName().'|'.$actor);
        $store->lock($key.':lock', 2)->block(1, function () use ($limit, $key) {
            abort_if($limit->tooManyAttempts($key, 60), 429);
            $limit->hit($key, 60);
        });
    }

    private function asAdmissionApi(Request $request): void
    {
        $user = $this->resolveAdminUser($request);
        $request->attributes->set('erp_user', ['id' => $user->id, 'role' => $user->role, 'branch_id' => $user->branch_id, 'name' => $user->name]);
    }
}
