<?php

use App\Http\Controllers\Academics\SupervisorSectionsController;
use App\Http\Controllers\Academics\AcademicResultsController;
use App\Http\Controllers\Academics\AcademicScheduleController;
use App\Http\Controllers\Academics\ClassroomLearningController;
use App\Http\Controllers\Academics\TeacherToolsController;
use App\Http\Controllers\Academics\TeacherCoverController;
use App\Http\Controllers\Web\AdminDashboardController;
use App\Http\Controllers\Web\AdminStaffRolesController;
use App\Http\Controllers\Web\DemoWorkspaceController;
use App\Http\Controllers\Web\ProviderConsoleController;
use App\Http\Controllers\Web\SetupWizardWebController;
use App\Http\Middleware\StaffWebAccess;
use App\Http\Controllers\Web\PortalActivationController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoWorkspaceController::class, 'landing']);
Route::post('/demo/request-otp', [DemoWorkspaceController::class, 'requestOtp'])->middleware('throttle:auth-login');
Route::post('/demo/verify-otp', [DemoWorkspaceController::class, 'verifyOtp'])->middleware('throttle:auth-login');
Route::post('/demo/exit', [DemoWorkspaceController::class, 'exitDemo']);

Route::get('/portal/activate', [PortalActivationController::class, 'show'])->name('portal.activate');
Route::post('/portal/activate', [PortalActivationController::class, 'activate'])->middleware('throttle:auth-login');

Route::get('/setup', [SetupWizardWebController::class, 'show']);
Route::post('/setup', [SetupWizardWebController::class, 'store']);

Route::prefix('provider/console')->group(function () {
    Route::get('/', [ProviderConsoleController::class, 'index']);
    Route::post('/login', [ProviderConsoleController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/save', [ProviderConsoleController::class, 'save']);
    Route::post('/reset-ai-usage', [ProviderConsoleController::class, 'resetAiUsage']);
    Route::post('/logout', [ProviderConsoleController::class, 'logout']);
});

Route::prefix('admin')->middleware([StaffWebAccess::class, 'audit.mutation'])->group(function () {
    Route::get('/login', [AdminDashboardController::class, 'showLogin'])->name('admin.staff.login');
    Route::post('/login', [AdminDashboardController::class, 'login'])->middleware('throttle:auth-login')->name('admin.staff.login.store');
    Route::post('/logout', [AdminDashboardController::class, 'logout'])->name('admin.staff.logout');
    Route::get('/password', [AdminDashboardController::class, 'showStaffPassword'])->name('admin.staff.password');
    Route::post('/password', [AdminDashboardController::class, 'changeStaffPassword'])->middleware('throttle:auth-login')->name('admin.staff.password.store');
    Route::get('/teacher/sections/{section}/subjects/{subject}', [AdminDashboardController::class, 'teacherRoster'])->whereNumber(['section', 'subject'])->name('admin.teacher.roster');

    Route::post('/branch-switch', [AdminDashboardController::class, 'switchBranch']);
    Route::post('/active-role', [AdminDashboardController::class, 'switchActiveRole'])->name('admin.active-role');
    Route::get('/', [AdminDashboardController::class, 'overview'])->name('admin.teacher.home');

    Route::prefix('/teacher/sections/{section}/subjects/{subject}/tools')->name('admin.teacher.tools.')->group(function () {
        Route::get('/{kind}', [TeacherToolsController::class, 'index'])->whereNumber(['section', 'subject'])->whereIn('kind', ['bank', 'homework', 'exams'])->name('index');
        Route::post('/{kind}', [TeacherToolsController::class, 'store'])->whereNumber(['section', 'subject'])->whereIn('kind', ['bank', 'homework', 'exams'])->name('store');
        Route::get('/exams/{exam}', [TeacherToolsController::class, 'exam'])->whereNumber(['section', 'subject', 'exam'])->name('exam');
        Route::post('/exams/{exam}/questions', [TeacherToolsController::class, 'addQuestion'])->whereNumber(['section', 'subject', 'exam'])->name('add-question');
    });

    Route::prefix('/teacher/cover')->name('admin.teacher.cover.')->group(function () {
        Route::get('/', [TeacherCoverController::class, 'index'])->name('index');
        Route::post('/requests', [TeacherCoverController::class, 'create'])->name('create');
        Route::get('/requests/{id}', [TeacherCoverController::class, 'detail'])->whereNumber('id')->name('detail');
        Route::post('/requests/{id}/{action}', [TeacherCoverController::class, 'decide'])->whereNumber('id')->whereIn('action', ['accept', 'decline', 'withdraw'])->name('decide');
        Route::get('/slots/{slot}/{date}', [TeacherCoverController::class, 'options'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('options');
        Route::get('/lessons/{slot}/{date}', [TeacherCoverController::class, 'lesson'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('lesson');
        Route::post('/lessons/{slot}/{date}', [TeacherCoverController::class, 'record'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
    });

    Route::prefix('/academic-cover')->name('admin.academic-cover.')->group(function () {
        Route::get('/', [TeacherCoverController::class, 'admin'])->name('index');
        Route::get('/requests/{id}', [TeacherCoverController::class, 'detail'])->whereNumber('id')->name('detail');
        Route::post('/requests/{id}/{action}', [TeacherCoverController::class, 'decide'])->whereNumber('id')->whereIn('action', ['approve', 'cancel'])->name('decide');
    });

    Route::prefix('/supervisor-sections')->name('admin.supervisor-sections.')->group(function () {
        Route::get('/', [SupervisorSectionsController::class, 'index'])->name('index');
        Route::post('/sections/{section}', [SupervisorSectionsController::class, 'assign'])->whereNumber('section')->name('assign');
        Route::post('/sections/{section}/supervisors/{user}/remove', [SupervisorSectionsController::class, 'remove'])->whereNumber(['section', 'user'])->name('remove');
        Route::post('/workflow', [SupervisorSectionsController::class, 'toggle'])->name('workflow');
    });

    Route::prefix('/academic-results')->name('admin.academic-results.')->group(function () {
        Route::get('/', [AcademicResultsController::class, 'staffIndex'])->name('index');
        Route::post('/rounds', [AcademicResultsController::class, 'createRound'])->name('create');
        Route::get('/rounds/{round}/sections/{section}/report', [AcademicResultsController::class, 'report'])->whereNumber(['round', 'section'])->name('report');
        Route::get('/rounds/{round}/sections/{section}/students', [AcademicResultsController::class, 'students'])->whereNumber(['round', 'section'])->name('students');
        Route::post('/rounds/{round}/plan', [AcademicResultsController::class, 'updatePlan'])->whereNumber('round')->name('plan');
        Route::post('/rounds/{round}/publish', [AcademicResultsController::class, 'publishRound'])->whereNumber('round')->name('publish');
        Route::get('/sections/{section}/subjects/{subject}/{assessment}', [AcademicResultsController::class, 'staffSheet'])->whereNumber(['section', 'subject', 'assessment'])->name('sheet');
        Route::post('/sections/{section}/subjects/{subject}/{assessment}/{decision}', [AcademicResultsController::class, 'review'])->whereNumber(['section', 'subject', 'assessment'])->whereIn('decision', ['approve', 'return'])->name('review');
    });

    Route::prefix('/teacher/sections/{section}/subjects/{subject}/learning')->name('admin.teacher.learning.')->group(function () {
        Route::get('/', [ClassroomLearningController::class, 'teacherIndex'])->whereNumber(['section','subject'])->name('index');
        Route::post('/', [ClassroomLearningController::class, 'create'])->whereNumber(['section','subject'])->name('create');
        Route::get('/{post}', [ClassroomLearningController::class, 'teacherDetail'])->whereNumber(['section','subject','post'])->name('detail');
        Route::post('/{post}', [ClassroomLearningController::class, 'save'])->whereNumber(['section','subject','post'])->name('save');
        Route::post('/{post}/publish', [ClassroomLearningController::class, 'publish'])->whereNumber(['section','subject','post'])->name('publish');
        Route::get('/{post}/file', [ClassroomLearningController::class, 'teacherFile'])->whereNumber(['section','subject','post'])->name('file');
        Route::get('/{post}/submissions', [ClassroomLearningController::class, 'reviewList'])->whereNumber(['section','subject','post'])->name('submissions');
        Route::post('/{post}/submissions/{submission}', [ClassroomLearningController::class, 'review'])->whereNumber(['section','subject','post','submission'])->name('review');
        Route::get('/{post}/submissions/{submission}/file', [ClassroomLearningController::class, 'submissionFile'])->whereNumber(['section','subject','post','submission'])->name('submission-file');
    });

    Route::get('/academic-learning/log', [ClassroomLearningController::class, 'supervisorLog'])->name('admin.academic-learning.log');

    Route::prefix('/teacher/sections/{section}/subjects/{subject}/results')->name('admin.teacher.results.')->group(function () {
        Route::get('/', [AcademicResultsController::class, 'teacherIndex'])->whereNumber(['section', 'subject'])->name('index');
        Route::post('/', [AcademicResultsController::class, 'create'])->whereNumber(['section', 'subject'])->name('create');
        Route::get('/{assessment}', [AcademicResultsController::class, 'teacherSheet'])->whereNumber(['section', 'subject', 'assessment'])->name('sheet');
        Route::post('/{assessment}/marks', [AcademicResultsController::class, 'save'])->whereNumber(['section', 'subject', 'assessment'])->name('save');
        Route::post('/{assessment}/submit', [AcademicResultsController::class, 'submit'])->whereNumber(['section', 'subject', 'assessment'])->name('submit');
    });

    Route::prefix('/teacher/sections/{section}/subjects/{subject}/schedule')->name('admin.teacher.schedule.')->group(function () {
        Route::get('/', [AcademicScheduleController::class, 'teacher'])->whereNumber(['section','subject'])->name('index');
        Route::get('/{slot}', [AcademicScheduleController::class, 'teacherChoose'])->whereNumber(['section','subject','slot'])->name('choose');
        Route::get('/{slot}/{date}', [AcademicScheduleController::class, 'teacherSheet'])->whereNumber(['section','subject','slot'])->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('sheet');
        Route::post('/{slot}/{date}', [AcademicScheduleController::class, 'teacherRecord'])->whereNumber(['section','subject','slot'])->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
    });

    Route::get('/academic-schedule', [AdminDashboardController::class, 'academicSchedule'])->name('admin.academic-schedule.index');
    Route::post('/academic-schedule/sections/{section}/slots', [AdminDashboardController::class, 'addAcademicSlot'])->whereNumber('section')->name('admin.academic-schedule.create');
    Route::post('/academic-schedule/slots/{slot}/end', [AdminDashboardController::class, 'endAcademicSlot'])->whereNumber('slot')->name('admin.academic-schedule.end');
    Route::get('/academic-schedule/sections/{section}/attendance', [AcademicScheduleController::class, 'adminChoose'])->whereNumber('section')->name('admin.academic-schedule.choose');
    Route::get('/academic-schedule/sections/{section}/attendance/{date}', [AcademicScheduleController::class, 'adminSheet'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('admin.academic-schedule.sheet');
    Route::post('/academic-schedule/sections/{section}/attendance/{date}', [AcademicScheduleController::class, 'adminRecord'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('admin.academic-schedule.record');

    Route::prefix('/attendance-duty')->name('admin.attendance-duty.')->group(function () {
        Route::get('/', [AcademicScheduleController::class, 'myDuties'])->name('index');
        Route::get('/sections/{section}', [AcademicScheduleController::class, 'dutyChoose'])->whereNumber('section')->name('choose');
        Route::get('/sections/{section}/{date}', [AcademicScheduleController::class, 'dutySheet'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('sheet');
        Route::post('/sections/{section}/{date}', [AcademicScheduleController::class, 'dutyRecord'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
    });
    Route::post('/academic-schedule/sections/{section}/duty', [AcademicScheduleController::class, 'assignDuty'])->whereNumber('section')->name('admin.academic-schedule.duty-assign');
    Route::post('/academic-schedule/duties/{duty}/end', [AcademicScheduleController::class, 'endDuty'])->whereNumber('duty')->name('admin.academic-schedule.duty-end');

    Route::get('/academic-enrollment', [AdminDashboardController::class, 'academicWorkspace'])->name('admin.academic');
    Route::post('/academic-enrollment/{action}', [AdminDashboardController::class, 'academicChange'])->name('admin.academic.change');
    Route::get('/admissions', [AdminDashboardController::class, 'admissions'])->name('admin.admissions');
    Route::post('/admissions', [AdminDashboardController::class, 'storeAdmission'])->name('admin.admissions.store');
    Route::post('/admissions/guardian-search', [AdminDashboardController::class, 'admissionSearch'])->name('admin.admissions.search');
    Route::post('/admissions/sibling-preview', [AdminDashboardController::class, 'admissionSiblingPreview'])->name('admin.admissions.siblings');
    Route::post('/admissions/{id}/review', [AdminDashboardController::class, 'reviewAdmissionParent'])->whereNumber('id')->name('admin.admissions.review');
    Route::post('/finance/invoices/draft-student', [AdminDashboardController::class, 'findStudentForDraft'])->name('admin.invoices.find-student');
    Route::get('/finance/invoices/student/{student}/new', [AdminDashboardController::class, 'newAdmissionInvoice'])->whereNumber('student')->name('admin.invoices.new');
    Route::post('/finance/invoices/student/{student}/new', [AdminDashboardController::class, 'storeAdmissionInvoice'])->whereNumber('student')->name('admin.invoices.create-draft');

    Route::get('/students/{student}', [AdminDashboardController::class, 'showStudentProfile'])->whereNumber('student')->name('admin.students.profile');
    Route::post('/students/{student}/profile', [AdminDashboardController::class, 'updateStudentProfile'])->whereNumber('student')->name('admin.students.update');
    Route::post('/students/{student}/portal/{recipient}', [AdminDashboardController::class, 'changeStudentPortal'])
        ->whereNumber('student')->whereIn('recipient', ['student', 'father', 'mother'])->name('admin.students.portal');

    Route::get('/branches', [AdminDashboardController::class, 'branches']);
    Route::post('/branches', [AdminDashboardController::class, 'storeBranch']);

    Route::get('/finance', [AdminDashboardController::class, 'finance']);
    Route::get('/finance/invoice-tax', [AdminDashboardController::class, 'showInvoiceTax'])->name('admin.invoice-tax');
    Route::post('/finance/invoice-tax', [AdminDashboardController::class, 'saveInvoiceTax'])->name('admin.invoice-tax.save');
    Route::prefix('finance/expenses')->name('admin.expenses.')->group(function () {
        Route::get('/', [AdminDashboardController::class, 'operatingExpenses'])->name('index');
        Route::post('/vendors', [AdminDashboardController::class, 'storeOperatingVendor'])->name('vendor');
        Route::get('/new', [AdminDashboardController::class, 'operatingExpenseForm'])->name('new');
        Route::post('/', [AdminDashboardController::class, 'saveOperatingExpense'])->name('create');
        Route::get('/bank-debits', [AdminDashboardController::class, 'operatingBankDebits'])->name('bank');
        Route::post('/bank-debits', [AdminDashboardController::class, 'storeOperatingBankDebit'])->name('bank.create');
        Route::post('/bank-debits/{id}/discard', [AdminDashboardController::class, 'storeOperatingBankDebit'])->whereNumber('id')->name('bank.discard');
        Route::get('/bank-debits/{id}/evidence', [AdminDashboardController::class, 'operatingDebitEvidence'])->whereNumber('id')->name('bank.evidence');
        Route::get('/{id}', [AdminDashboardController::class, 'showOperatingExpense'])->whereNumber('id')->name('show');
        Route::get('/{id}/edit', [AdminDashboardController::class, 'operatingExpenseForm'])->whereNumber('id')->name('edit');
        Route::post('/{id}/edit', [AdminDashboardController::class, 'saveOperatingExpense'])->whereNumber('id')->name('update');
        Route::get('/{id}/evidence/{payment?}', [AdminDashboardController::class, 'operatingExpenseEvidence'])->whereNumber(['id', 'payment'])->name('evidence');
        Route::post('/{id}/{action}', [AdminDashboardController::class, 'actOnOperatingExpense'])->whereNumber('id')
            ->whereIn('action', ['submit', 'discard', 'return', 'approve', 'pay', 'bank-confirm', 'bank-discard', 'reverse'])->name('act');
    });
    Route::get('/finance/other-revenue', [AdminDashboardController::class, 'otherRevenue'])->name('admin.other-revenue.index');
    Route::post('/finance/other-revenue', [AdminDashboardController::class, 'createOtherRevenue'])->name('admin.other-revenue.create');
    Route::get('/finance/other-revenue/categories', [AdminDashboardController::class, 'otherRevenueCategories'])->name('admin.other-revenue.categories');
    Route::post('/finance/other-revenue/categories', [AdminDashboardController::class, 'addOtherRevenueCategory'])->name('admin.other-revenue.categories.add');
    Route::post('/finance/other-revenue/categories/{id}/status', [AdminDashboardController::class, 'setOtherRevenueCategoryStatus'])
        ->whereNumber('id')->name('admin.other-revenue.categories.status');
    Route::get('/finance/other-revenue/{id}', [AdminDashboardController::class, 'showOtherRevenue'])->whereNumber('id')->name('admin.other-revenue.show');
    Route::get('/finance/other-revenue/{id}/evidence', [AdminDashboardController::class, 'otherRevenueEvidence'])->whereNumber('id')->name('admin.other-revenue.evidence');
    Route::post('/finance/other-revenue/{id}/correct', [AdminDashboardController::class, 'correctOtherRevenue'])->whereNumber('id')->name('admin.other-revenue.correct');
    Route::post('/finance/other-revenue/{id}/{action}', [AdminDashboardController::class, 'actOnOtherRevenue'])
        ->whereNumber('id')->whereIn('action', ['post', 'discard'])->name('admin.other-revenue.act');
    Route::get('/finance/invoices', [AdminDashboardController::class, 'invoiceRegister'])->name('admin.invoices.index');
    Route::get('/finance/invoices/{id}', [AdminDashboardController::class, 'showInvoice'])->whereNumber('id')->name('admin.invoices.show');
    Route::post('/finance/invoices/{id}/{action}', [AdminDashboardController::class, 'actOnInvoice'])
        ->whereNumber('id')->whereIn('action', ['draft', 'post', 'append', 'credit', 'payment', 'discount'])->name('admin.invoices.act');
    Route::get('/payment-notices/{id}/receipt', [AdminDashboardController::class, 'paymentNoticeReceipt']);
    Route::post('/payment-notices/{id}/analyze-receipt', [AdminDashboardController::class, 'analyzePaymentNoticeReceipt'])->middleware('throttle:6,1');
    Route::post('/payment-notices/{id}/approve', [AdminDashboardController::class, 'approvePaymentNotice']);
    Route::post('/payment-notices/{id}/confirm-manually', [AdminDashboardController::class, 'confirmPaymentNoticeManually']);
    Route::post('/bank-reconciliations/{id}/link-payment', [AdminDashboardController::class, 'reconcileManualPayment']);
    Route::post('/payment-notices/{id}/reject', [AdminDashboardController::class, 'rejectPaymentNotice']);

    Route::get('/hr', [AdminDashboardController::class, 'hr'])->name('admin.hr.index');
    Route::post('/hr/employees', [AdminDashboardController::class, 'storeEmployee'])->name('admin.hr.employees.store');
    Route::post('/hr/employees/{employee}', [AdminDashboardController::class, 'updateEmployee'])->whereNumber('employee')->name('admin.hr.employees.update');
    Route::post('/hr/employees/{employee}/status', [AdminDashboardController::class, 'setEmployeeStatus'])->whereNumber('employee')->name('admin.hr.employees.status');
    Route::post('/hr/attendance', [AdminDashboardController::class, 'storeEmployeeAttendance'])->name('admin.hr.attendance.store');
    Route::post('/hr/payroll', [AdminDashboardController::class, 'generatePayroll'])->name('admin.hr.payroll.generate');
    Route::get('/courses', [AdminDashboardController::class, 'courses']);
    Route::post('/courses/import-pack', [AdminDashboardController::class, 'importVisualPack']);

    Route::get('/reports', [AdminDashboardController::class, 'reports']);
    Route::get('/reports/financial-ledger', [AdminDashboardController::class, 'financialLedgerReports'])->name('admin.financial-ledger');
    Route::post('/reports/ai-advisor', [AdminDashboardController::class, 'runAiAdvisor']);
    Route::get('/audit-logs', [AdminDashboardController::class, 'auditLogs']);

    Route::get('/institution', [AdminDashboardController::class, 'institution']);
    Route::get('/institution/invoice-print-contact', [AdminDashboardController::class, 'invoicePrintContact'])->name('admin.invoice-print-contact');
    Route::post('/institution/invoice-print-contact', [AdminDashboardController::class, 'updateInvoicePrintContact'])->name('admin.invoice-print-contact.store');
    Route::get('/staff-roles', [AdminDashboardController::class, 'staffRoles'])->name('admin.staff-roles.index');
    Route::post('/staff-roles/assign', [AdminStaffRolesController::class, 'assign'])->name('admin.staff-roles.assign');
    Route::post('/staff-roles/assign-new', [AdminStaffRolesController::class, 'assignNew'])->name('admin.staff-roles.assign-new');
    Route::post('/staff-roles/assign-self', [AdminStaffRolesController::class, 'assignSelf'])->name('admin.staff-roles.assign-self');
    Route::post('/staff-roles/{assignment}/revoke', [AdminStaffRolesController::class, 'revoke'])->whereNumber('assignment')->name('admin.staff-roles.revoke');
    Route::post('/roles/{code}', [AdminDashboardController::class, 'updateRole']);
});
