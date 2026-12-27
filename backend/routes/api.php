<?php

use App\Http\Controllers\Academics\SupervisorSectionsController;
use App\Http\Controllers\Academics\AcademicResultsController;
use App\Http\Controllers\Academics\AcademicScheduleController;
use App\Http\Controllers\Academics\ClassroomLearningController;
use App\Http\Controllers\Academics\TeacherToolsController;
use App\Http\Controllers\Academics\TeacherCoverController;
use App\Http\Controllers\Api\V1\AcademicCatalogController;
use App\Http\Controllers\Api\V1\AiAssistantController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\BankReviewController;
use App\Http\Controllers\Api\V1\BehaviorController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CourseController;
use App\Http\Controllers\Api\V1\EmployeeAttendanceController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ExamController;
use App\Http\Controllers\Api\V1\FeeStructureController;
use App\Http\Controllers\Api\V1\FinancialSettingController;
use App\Http\Controllers\Api\V1\FiscalClosingController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\PortalController;
use App\Http\Controllers\Api\V1\QuestionBankController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SetupController;
use App\Http\Controllers\Api\V1\StudentAdmissionController;
use App\Http\Controllers\Api\V1\StudentCreditController;
use App\Http\Controllers\Api\V1\TimetableController;
use App\Http\Controllers\Api\V1\TeacherWorkspaceController;
use App\Http\Controllers\Api\V1\TransportController;
use App\Http\Controllers\Web\AdminDashboardController;
use App\Http\Middleware\BranchIsolationMiddleware;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/branding', [SetupController::class, 'branding']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');

    // Developer / Service Provider-only Add-on Licensing
    Route::post('/provider/features', [SetupController::class, 'provisionAddons'])
        ->middleware(['provider', 'throttle:auth-login']);

    Route::middleware([BranchIsolationMiddleware::class, 'throttle:api-user'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:auth-login')->name('api.auth.change-password');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
        Route::post('/auth/active-role', [AuthController::class, 'activeRole'])->name('api.auth.active-role');

        Route::get('/teacher/workspace', [TeacherWorkspaceController::class, 'index'])->middleware('role:teacher')->name('api.teacher.workspace');
        Route::get('/teacher/sections/{section}/subjects/{subject}/students', [TeacherWorkspaceController::class, 'roster'])
            ->whereNumber(['section', 'subject'])->middleware(['role:teacher', 'permission:students.view'])->name('api.teacher.roster');

        Route::get('/academic-setup', [AdminDashboardController::class, 'academicApiWorkspace'])->name('api.academic-setup');
        Route::post('/academic-setup/{action}', [AdminDashboardController::class, 'academicApiChange'])->name('api.academic-setup.change');

        // Institution Setup & Customizable Administrative Roles
        Route::get('/setup/status', [SetupController::class, 'status'])->middleware('permission:setup.manage');
        Route::post('/setup/configure', [SetupController::class, 'configure'])->middleware('permission:setup.manage');
        Route::put('/roles/{code}', [SetupController::class, 'updateRolePermissions'])->middleware('permission:setup.manage');

        Route::prefix('/teacher/sections/{section}/subjects/{subject}/tools')->middleware('role:teacher')->name('api.teacher.tools.')->group(function () {
            Route::get('/{kind}', [TeacherToolsController::class, 'index'])->whereNumber(['section', 'subject'])->whereIn('kind', ['bank', 'homework', 'exams'])->name('index');
            Route::post('/{kind}', [TeacherToolsController::class, 'store'])->whereNumber(['section', 'subject'])->whereIn('kind', ['bank', 'homework', 'exams'])->name('store');
            Route::get('/exams/{exam}', [TeacherToolsController::class, 'exam'])->whereNumber(['section', 'subject', 'exam'])->name('exam');
            Route::post('/exams/{exam}/questions', [TeacherToolsController::class, 'addQuestion'])->whereNumber(['section', 'subject', 'exam'])->name('add-question');
        });

        Route::prefix('/teacher/cover')->middleware('role:teacher')->name('api.teacher.cover.')->group(function () {
            Route::get('/', [TeacherCoverController::class, 'index'])->name('index');
            Route::post('/requests', [TeacherCoverController::class, 'create'])->name('create');
            Route::get('/requests/{id}', [TeacherCoverController::class, 'detail'])->whereNumber('id')->name('detail');
            Route::post('/requests/{id}/{action}', [TeacherCoverController::class, 'decide'])->whereNumber('id')->whereIn('action', ['accept', 'decline', 'withdraw'])->name('decide');
            Route::get('/slots/{slot}/{date}', [TeacherCoverController::class, 'options'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('options');
            Route::get('/lessons/{slot}/{date}', [TeacherCoverController::class, 'lesson'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('lesson');
            Route::post('/lessons/{slot}/{date}', [TeacherCoverController::class, 'record'])->whereNumber('slot')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
        });

        Route::prefix('/academic-cover')->name('api.academic-cover.')->group(function () {
            Route::get('/', [TeacherCoverController::class, 'admin'])->name('index');
            Route::get('/requests/{id}', [TeacherCoverController::class, 'detail'])->whereNumber('id')->name('detail');
            Route::post('/requests/{id}/{action}', [TeacherCoverController::class, 'decide'])->whereNumber('id')->whereIn('action', ['approve', 'cancel'])->name('decide');
        });

        Route::prefix('/supervisor-sections')->name('api.supervisor-sections.')->group(function () {
            Route::get('/', [SupervisorSectionsController::class, 'index'])->name('index');
            Route::post('/sections/{section}', [SupervisorSectionsController::class, 'assign'])->whereNumber('section')->name('assign');
            Route::post('/sections/{section}/supervisors/{user}/remove', [SupervisorSectionsController::class, 'remove'])->whereNumber(['section', 'user'])->name('remove');
            Route::post('/workflow', [SupervisorSectionsController::class, 'toggle'])->name('workflow');
        });

        Route::prefix('/academic-results')->name('api.academic-results.')->group(function () {
            Route::get('/', [AcademicResultsController::class, 'staffIndex'])->name('index');
            Route::post('/rounds', [AcademicResultsController::class, 'createRound'])->name('create');
            Route::get('/rounds/{round}/sections/{section}/report', [AcademicResultsController::class, 'report'])->whereNumber(['round', 'section'])->name('report');
            Route::get('/rounds/{round}/sections/{section}/students', [AcademicResultsController::class, 'students'])->whereNumber(['round', 'section'])->name('students');
            Route::post('/rounds/{round}/plan', [AcademicResultsController::class, 'updatePlan'])->whereNumber('round')->name('plan');
            Route::post('/rounds/{round}/publish', [AcademicResultsController::class, 'publishRound'])->whereNumber('round')->name('publish');
            Route::get('/sections/{section}/subjects/{subject}/{assessment}', [AcademicResultsController::class, 'staffSheet'])->whereNumber(['section', 'subject', 'assessment'])->name('sheet');
            Route::post('/sections/{section}/subjects/{subject}/{assessment}/{decision}', [AcademicResultsController::class, 'review'])->whereNumber(['section', 'subject', 'assessment'])->whereIn('decision', ['approve', 'return'])->name('review');
        });

        Route::prefix('/teacher/sections/{section}/subjects/{subject}/learning')->middleware('role:teacher')->name('api.teacher.learning.')->group(function () {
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

        Route::get('/academic-learning/log', [ClassroomLearningController::class, 'supervisorLog'])->name('api.academic-learning.log');

        Route::prefix('/teacher/sections/{section}/subjects/{subject}/results')->middleware('role:teacher')->name('api.teacher.results.')->group(function () {
            Route::get('/', [AcademicResultsController::class, 'teacherIndex'])->whereNumber(['section', 'subject'])->name('index');
            Route::post('/', [AcademicResultsController::class, 'create'])->whereNumber(['section', 'subject'])->name('create');
            Route::get('/{assessment}', [AcademicResultsController::class, 'teacherSheet'])->whereNumber(['section', 'subject', 'assessment'])->name('sheet');
            Route::post('/{assessment}/marks', [AcademicResultsController::class, 'save'])->whereNumber(['section', 'subject', 'assessment'])->name('save');
            Route::post('/{assessment}/submit', [AcademicResultsController::class, 'submit'])->whereNumber(['section', 'subject', 'assessment'])->name('submit');
        });

        Route::prefix('/teacher/sections/{section}/subjects/{subject}/schedule')->middleware('role:teacher')->name('api.teacher.schedule.')->group(function () {
            Route::get('/', [AcademicScheduleController::class, 'teacher'])->whereNumber(['section','subject'])->name('index');
            Route::get('/{slot}/{date}', [AcademicScheduleController::class, 'teacherSheet'])->whereNumber(['section','subject','slot'])->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('sheet');
            Route::post('/{slot}/{date}', [AcademicScheduleController::class, 'teacherRecord'])->whereNumber(['section','subject','slot'])->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
        });

        Route::prefix('/academic-schedule')->name('api.academic-schedule.')->group(function () {
            Route::get('/', [AcademicScheduleController::class, 'apiAdmin'])->name('index');
            Route::post('/sections/{section}/slots', [AcademicScheduleController::class, 'apiCreateSlot'])->whereNumber('section')->name('create');
            Route::post('/slots/{slot}/end', [AcademicScheduleController::class, 'apiEndSlot'])->whereNumber('slot')->name('end');
            Route::post('/sections/{section}/duty', [AcademicScheduleController::class, 'assignDuty'])->whereNumber('section')->name('duty-assign');
            Route::post('/duties/{duty}/end', [AcademicScheduleController::class, 'endDuty'])->whereNumber('duty')->name('duty-end');
            Route::get('/sections/{section}/attendance/{date}', [AcademicScheduleController::class, 'adminSheet'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('sheet');
            Route::post('/sections/{section}/attendance/{date}', [AcademicScheduleController::class, 'adminRecord'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
        });

        Route::prefix('/attendance-duty')->name('api.attendance-duty.')->group(function () {
            Route::get('/', [AcademicScheduleController::class, 'myDuties'])->name('index');
            Route::get('/sections/{section}/{date}', [AcademicScheduleController::class, 'dutySheet'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('sheet');
            Route::post('/sections/{section}/{date}', [AcademicScheduleController::class, 'dutyRecord'])->whereNumber('section')->where('date','[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('record');
        });

        // Guardian & Student Companion Portal
        Route::middleware('permission:portal.access')->group(function () {
            Route::get('/portal/overview', [PortalController::class, 'overview']);
            Route::prefix('/portal/learning')->middleware('feature:courses')->name('api.portal.learning.')->group(function () {
                Route::get('/', [ClassroomLearningController::class, 'portalIndex'])->name('index');
                Route::get('/{post}', [ClassroomLearningController::class, 'portalDetail'])->whereNumber('post')->name('detail');
                Route::get('/{post}/file', [ClassroomLearningController::class, 'portalPostFile'])->whereNumber('post')->name('file');
                Route::post('/{post}/submission', [ClassroomLearningController::class, 'submit'])->whereNumber('post')->name('submit');
                Route::get('/{post}/submission/file', [ClassroomLearningController::class, 'portalSubmissionFile'])->whereNumber('post')->name('submission-file');
            });
            Route::get('/portal/courses/{courseId}/materials/{materialId}/download', [PortalController::class, 'downloadCourseMaterial'])
                ->middleware('feature:student_portal');
            Route::get('/portal/assignments/{assignmentId}/attachment', [PortalController::class, 'downloadAssignmentAttachment'])
                ->middleware('feature:student_portal');
            Route::post('/portal/assignments/{assignmentId}/submit', [PortalController::class, 'submitAssignment'])
                ->middleware('feature:student_portal');
            Route::get('/portal/lessons/{lessonId}/visuals/{visualId}/image', [PortalController::class, 'lessonVisualImage'])
                ->middleware('feature:student_portal');
            Route::post('/portal/lessons/{lessonId}/ai-study', [PortalController::class, 'lessonAiStudy'])
                ->middleware(['feature:student_portal', 'throttle:ai-user']);
            Route::post('/portal/payment-notices', [PortalController::class, 'submitPaymentNotice'])
                ->middleware(['feature:guardian_portal', 'permission:notices.submit']);
            Route::get('/portal/payment-notices/{id}/receipt', [PortalController::class, 'guardianReceiptImage'])
                ->middleware('feature:guardian_portal');
        });

        // Core: Academic Catalog (Grades, Courses/Subjects, Teachers, Students, Fee Structures)
        Route::get('/academic-catalog', [AcademicCatalogController::class, 'catalog'])
            ->middleware('permission:setup.manage,courses.manage,timetable.manage,fees.manage,students.admit,exams.manage,attendance.manage,invoices.view,reports.view');
        Route::post('/grades', [AcademicCatalogController::class, 'storeGrade'])
            ->middleware('permission:setup.manage,courses.manage,timetable.manage,fees.manage,students.admit,exams.manage');
        Route::post('/grades/seed-defaults', [AcademicCatalogController::class, 'seedStandardGrades'])
            ->middleware('permission:setup.manage,courses.manage,timetable.manage,fees.manage,students.admit');
        Route::delete('/grades/{id}', [AcademicCatalogController::class, 'deleteGrade'])
            ->middleware('permission:setup.manage,courses.manage');
        Route::post('/subjects', [AcademicCatalogController::class, 'storeSubject'])
            ->middleware('permission:setup.manage,courses.manage,timetable.manage,exams.manage');

        // Core: Branches
        Route::get('/branches', [BranchController::class, 'index'])->middleware('permission:branches.view');
        Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:branches.manage');

        // Core: Fee Structures & Complete Financial Settings
        Route::get('/fee-structures', [FeeStructureController::class, 'index'])
            ->middleware('permission:fees.manage,invoices.view,students.admit');
        Route::post('/fee-structures', [FeeStructureController::class, 'store'])
            ->middleware('permission:fees.manage');
        Route::get('/financial-settings', [FinancialSettingController::class, 'show'])
            ->middleware('permission:fees.manage,invoices.view,payroll.manage,reports.view,setup.manage');
        Route::put('/financial-settings', [FinancialSettingController::class, 'update'])
            ->middleware('permission:fees.manage,setup.manage');

        // Stakeholder Reports (Permission & Branch-Scoped)
        Route::get('/reports/overview', [ReportController::class, 'overview'])
            ->middleware('permission:reports.view');
        Route::get('/reports/export', [ReportController::class, 'export'])
            ->middleware('permission:reports.view');
        Route::post('/reports/ai-insights', [ReportController::class, 'aiInsights'])
            ->middleware(['feature:ai_assistant', 'permission:reports.ai_advisor,reports.view', 'throttle:ai-user']);

        // System Audit Trail (Who did what, when, and where)
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('permission:reports.view,setup.manage');

        // Core: Admissions, Students & Inter-Branch Transfers
        Route::get('/students', [StudentAdmissionController::class, 'index'])->middleware('permission:students.view');
        Route::post('/students', [StudentAdmissionController::class, 'store'])->middleware('permission:students.admit');
        Route::get('/admissions/grades', [StudentAdmissionController::class, 'grades'])->middleware('permission:students.admit');
        Route::post('/admissions/guardian-search', [StudentAdmissionController::class, 'guardianSearch'])->middleware(['permission:students.admit', 'throttle:60,1']);
        Route::post('/admissions/sibling-preview', [StudentAdmissionController::class, 'siblingPreview'])->middleware(['permission:students.admit', 'throttle:60,1']);
        Route::post('/students/{id}/portal-accounts', [StudentAdmissionController::class, 'resetPortalAccounts'])
            ->middleware('permission:students.admit');
        Route::get('/students/{id}/transfer-destinations', [StudentAdmissionController::class, 'transferDestinations'])
            ->whereNumber('id')->middleware('permission:students.transfer');
        Route::post('/students/{id}/transfer', [StudentAdmissionController::class, 'transfer'])
            ->middleware('permission:students.transfer');

        // Core: Invoices, Payments & Bank Reconciliation
        Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('permission:invoices.view');
        Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('permission:invoices.manage');
        Route::get('/invoices/annual-duplicates', [InvoiceController::class, 'annualDuplicates'])->middleware('permission:invoices.view');
        Route::get('/invoices/{id}', [InvoiceController::class, 'show'])->whereNumber('id')->middleware('permission:invoices.view');
        Route::put('/invoices/{id}/draft-items', [InvoiceController::class, 'replaceDraftItems'])->middleware('permission:invoices.manage');
        Route::put('/invoices/{id}/draft-discount', [InvoiceController::class, 'setDraftDiscount'])->whereNumber('id')->middleware('permission:invoices.manage');
        Route::post('/invoices/{id}/post-draft', [InvoiceController::class, 'postDraft'])->middleware('permission:invoices.manage');
        Route::post('/invoices/{id}/annual-items', [InvoiceController::class, 'appendAnnualItem'])
            ->middleware(['permission:invoices.manage', 'role:finance_manager,super_admin']);
        Route::post('/invoices/{id}/resolve-annual-duplicate', [InvoiceController::class, 'resolveAnnualDuplicate'])
            ->middleware(['permission:invoices.manage', 'role:finance_manager,super_admin']);
        Route::post('/invoices/{id}/payments', [InvoiceController::class, 'recordPayment'])
            ->middleware('permission:invoices.manage');
        Route::post('/invoices/{id}/credit-note', [InvoiceController::class, 'creditNote'])
            ->middleware(['permission:invoices.manage', 'role:finance_manager,super_admin']);
        Route::post('/students/{id}/additional-fee-invoices', [StudentCreditController::class, 'issueAdditionalFee'])
            ->middleware(['permission:invoices.manage', 'role:finance_manager,super_admin']);
        Route::prefix('student-credits')->middleware(['permission:invoices.manage', 'role:finance_manager,super_admin'])->group(function () {
            Route::get('/', [StudentCreditController::class, 'index']);
            Route::post('/{id}/allocate', [StudentCreditController::class, 'allocate']);
        });

        Route::get('/bank-reconciliations', [BankReconciliationController::class, 'index'])
            ->middleware(['permission:payments.reconcile', 'bank.branch']);
        Route::post('/bank-reconciliations/import', [BankReconciliationController::class, 'import'])
            ->middleware(['permission:payments.reconcile', 'bank.branch']);
        Route::post('/bank-reconciliations/{id}/link-payment', [BankReconciliationController::class, 'reconcileManualPayment'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:bank_statements']);
        Route::post('/bank-payments/{id}/confirm', [BankReconciliationController::class, 'confirmDirect'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:pending_bank_payments']);
        Route::prefix('bank-review')->middleware(['permission:payments.reconcile', 'role:finance_manager,super_admin'])->group(function () {
            Route::get('/', [BankReviewController::class, 'index'])->middleware('bank.branch');
            Route::post('/statements/{id}/exclude', [BankReviewController::class, 'excludeStatement'])->middleware('bank.branch:bank_statements');
            Route::post('/statements/{id}/restore', [BankReviewController::class, 'restoreStatement'])->middleware('bank.branch:bank_statements');
            Route::post('/statements/{id}/complete-evidence', [BankReviewController::class, 'completeEvidence'])->middleware('bank.branch:bank_statements');
            Route::post('/direct-drafts/{id}/revise', [BankReviewController::class, 'reviseDraft'])->middleware('bank.branch:pending_bank_payments');
            Route::post('/direct-drafts/{id}/cancel', [BankReviewController::class, 'cancelDraft'])->middleware('bank.branch:pending_bank_payments');
        });
        Route::get('/payment-notices', [BankReconciliationController::class, 'paymentNotices'])
            ->middleware(['permission:payments.reconcile', 'bank.branch']);
        Route::post('/payment-notices', [BankReconciliationController::class, 'submitByStaff'])
            ->middleware('permission:notices.submit');
        Route::post('/payment-notices/{id}/approve', [BankReconciliationController::class, 'approveNotice'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:payment_notices']);
        Route::post('/payment-notices/{id}/confirm-manually', [BankReconciliationController::class, 'confirmNoticeManually'])
            ->middleware(['permission:payments.reconcile', 'role:finance_manager,super_admin', 'bank.branch:payment_notices']);
        Route::post('/payment-notices/{id}/reject', [BankReconciliationController::class, 'rejectNotice'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:payment_notices']);
        Route::post('/payment-notices/{id}/analyze-receipt', [BankReconciliationController::class, 'analyzeReceipt'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:payment_notices', 'throttle:6,1']);
        Route::get('/payment-notices/{id}/receipt', [BankReconciliationController::class, 'receiptImage'])
            ->middleware(['permission:payments.reconcile', 'bank.branch:payment_notices']);

        // Core: Attendance, Timetables & Exams
        Route::get('/attendances', [AttendanceController::class, 'index'])->middleware('permission:attendance.manage,reports.view');
        Route::post('/attendances', [AttendanceController::class, 'store'])->middleware('permission:attendance.manage');
        Route::get('/timetables', [TimetableController::class, 'index'])->middleware('permission:timetable.manage,reports.view');
        Route::post('/timetables', [TimetableController::class, 'store'])->middleware('permission:timetable.manage');
        Route::get('/exams', [ExamController::class, 'index'])->middleware('permission:exams.manage,exams.print,reports.view');
        Route::post('/exams', [ExamController::class, 'store'])->middleware('permission:exams.manage');
        Route::get('/exams/{id}/questions', [ExamController::class, 'questions'])
            ->middleware('permission:exams.manage,exams.print,reports.view');
        Route::post('/exams/{id}/questions', [ExamController::class, 'addQuestion'])->middleware('permission:exams.manage');
        Route::post('/exams/{id}/import-from-bank', [ExamController::class, 'importFromQuestionBank'])->middleware('permission:exams.manage');
        Route::delete('/exams/{id}/questions/{questionId}', [ExamController::class, 'deleteQuestion'])
            ->middleware('permission:exams.manage');
        Route::post('/exams/{id}/toggle-print', [ExamController::class, 'togglePrintAccess'])
            ->middleware('permission:exams.manage');
        Route::get('/exams/{id}/paper', [ExamController::class, 'paper'])
            ->middleware('permission:exams.manage,exams.print');
        Route::post('/exams/{id}/grades', [ExamController::class, 'recordGrade'])->middleware('permission:exams.manage');
        Route::get('/students/{studentId}/certificate', [ExamController::class, 'certificate'])
            ->middleware('permission:exams.manage,reports.view');

        // Core Finance: Fiscal Closing & Opening Balance Rollover
        Route::middleware(['permission:fiscal.close', 'role:finance_manager,super_admin'])->group(function () {
            Route::get('/fiscal-closings', [FiscalClosingController::class, 'index']);
            Route::post('/fiscal-closings/close-year', [FiscalClosingController::class, 'closeYear']);
            Route::post('/fiscal-closings/lock-period', [FiscalClosingController::class, 'lockPeriod']);
        });

        Route::middleware(['feature:hr_payroll'])->group(function () {
            Route::get('/employees', [EmployeeController::class, 'index'])->middleware('permission:hr.manage');
            Route::get('/employees/roles', [EmployeeController::class, 'assignableRoles'])->middleware('permission:hr.manage');
            Route::post('/employees', [EmployeeController::class, 'store'])->middleware('permission:hr.manage');
            // Separated Staff & Barcode Attendance (Strictly General Director & HR via hr.attendance)
            Route::get('/employee-attendances', [EmployeeAttendanceController::class, 'index'])
                ->middleware('permission:hr.attendance');
            Route::post('/employee-attendances', [EmployeeAttendanceController::class, 'store'])
                ->middleware('permission:hr.attendance');
            Route::get('/employee-attendances/branch-barcode', [EmployeeAttendanceController::class, 'branchBarcode'])
                ->middleware('permission:hr.attendance');
            Route::post('/employee-attendances/scan-barcode', [EmployeeAttendanceController::class, 'scanBarcode'])
                ->middleware('permission:hr.attendance');
            Route::get('/payrolls', [PayrollController::class, 'index'])->middleware('permission:payroll.manage');
            Route::get('/payrolls/{id}', [PayrollController::class, 'show'])->middleware('permission:payroll.manage');
            Route::post('/payrolls/generate', [PayrollController::class, 'generate'])->middleware('permission:payroll.manage');
        });

        Route::middleware(['feature:courses', 'permission:courses.manage'])->group(function () {
            Route::get('/courses', [CourseController::class, 'index']);
            Route::post('/courses', [CourseController::class, 'store']);
            Route::post('/courses/{courseId}/lessons', [CourseController::class, 'addLesson']);
            Route::post('/courses/{courseId}/assignments', [CourseController::class, 'addAssignment']);
            Route::get('/courses/{courseId}/assignments/{assignmentId}/attachment', [CourseController::class, 'downloadAssignmentAttachment']);
            Route::get('/courses/{courseId}/assignments/{assignmentId}/submissions', [CourseController::class, 'assignmentSubmissions']);
            Route::get('/courses/{courseId}/assignments/{assignmentId}/submissions/{submissionId}/download', [CourseController::class, 'downloadSubmission']);
            Route::post('/courses/{courseId}/materials', [CourseController::class, 'uploadPdf']);
            Route::get('/courses/{courseId}/materials/{materialId}/download', [CourseController::class, 'downloadPdf']);
            Route::get('/courses/{courseId}/visuals', [CourseController::class, 'visuals']);
            Route::get('/courses/{courseId}/visuals/{visualId}/image', [CourseController::class, 'visualImage']);
        });

        Route::middleware(['feature:behavior', 'permission:behavior.manage'])->group(function () {
            Route::get('/behaviors', [BehaviorController::class, 'index']);
            Route::post('/behaviors', [BehaviorController::class, 'store']);
        });

        Route::middleware(['feature:question_bank', 'permission:questions.manage'])->group(function () {
            Route::get('/question-bank', [QuestionBankController::class, 'index']);
            Route::post('/question-bank', [QuestionBankController::class, 'store']);
        });

        Route::middleware(['feature:inventory', 'permission:inventory.manage'])->group(function () {
            Route::get('/inventory/items', [InventoryController::class, 'items']);
            Route::post('/inventory/items', [InventoryController::class, 'storeItem']);
            Route::post('/inventory/items/{id}/issue', [InventoryController::class, 'issueItem']);
            Route::get('/inventory/custodies', [InventoryController::class, 'custodies']);
            Route::post('/inventory/custodies', [InventoryController::class, 'assignCustody']);
            Route::post('/inventory/custodies/{id}/return', [InventoryController::class, 'returnCustody']);
        });

        Route::middleware(['feature:transport', 'permission:transport.manage'])->group(function () {
            Route::get('/transport-routes', [TransportController::class, 'index']);
            Route::post('/transport-routes', [TransportController::class, 'store']);
            Route::post('/transport-routes/assign-student', [TransportController::class, 'assignStudent']);
        });

        // AI Assistant Add-on (Gemini Backend Proxy + Queue + Cache + Per-User & Monthly EDoS Guards)
        Route::middleware(['feature:ai_assistant', 'permission:ai.use'])->group(function () {
            Route::get('/ai/generations', [AiAssistantController::class, 'index']);
            Route::get('/ai/generations/{id}', [AiAssistantController::class, 'show']);
            Route::post('/ai/generate', [AiAssistantController::class, 'generate'])->middleware('throttle:ai-user');
            Route::post('/ai/generations/{id}/approve', [AiAssistantController::class, 'approve']);
            Route::post('/ai/generations/{id}/reject', [AiAssistantController::class, 'reject']);
        });
    });
});
