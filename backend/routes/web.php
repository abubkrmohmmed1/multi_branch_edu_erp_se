<?php

use App\Http\Controllers\Web\AdminDashboardController;
use App\Http\Controllers\Web\DemoWorkspaceController;
use App\Http\Controllers\Web\ProviderConsoleController;
use App\Http\Controllers\Web\SetupWizardWebController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoWorkspaceController::class, 'landing']);
Route::post('/demo/request-otp', [DemoWorkspaceController::class, 'requestOtp'])->middleware('throttle:auth-login');
Route::post('/demo/verify-otp', [DemoWorkspaceController::class, 'verifyOtp'])->middleware('throttle:auth-login');
Route::post('/demo/exit', [DemoWorkspaceController::class, 'exitDemo']);

Route::get('/setup', [SetupWizardWebController::class, 'show']);
Route::post('/setup', [SetupWizardWebController::class, 'store']);

Route::prefix('provider/console')->group(function () {
    Route::get('/', [ProviderConsoleController::class, 'index']);
    Route::post('/login', [ProviderConsoleController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/save', [ProviderConsoleController::class, 'save']);
    Route::post('/reset-ai-usage', [ProviderConsoleController::class, 'resetAiUsage']);
    Route::post('/logout', [ProviderConsoleController::class, 'logout']);
});

Route::prefix('admin')->middleware('audit.mutation')->group(function () {
    Route::get('/login', [AdminDashboardController::class, 'showLogin']);
    Route::post('/login', [AdminDashboardController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/logout', [AdminDashboardController::class, 'logout']);

    Route::post('/branch-switch', [AdminDashboardController::class, 'switchBranch']);
    Route::get('/', [AdminDashboardController::class, 'overview']);

    Route::get('/branches', [AdminDashboardController::class, 'branches']);
    Route::post('/branches', [AdminDashboardController::class, 'storeBranch']);

    Route::get('/finance', [AdminDashboardController::class, 'finance']);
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
        ->whereNumber('id')->whereIn('action', ['draft', 'post', 'append', 'credit', 'payment'])->name('admin.invoices.act');
    Route::get('/payment-notices/{id}/receipt', [AdminDashboardController::class, 'paymentNoticeReceipt']);
    Route::post('/payment-notices/{id}/analyze-receipt', [AdminDashboardController::class, 'analyzePaymentNoticeReceipt'])->middleware('throttle:6,1');
    Route::post('/payment-notices/{id}/approve', [AdminDashboardController::class, 'approvePaymentNotice']);
    Route::post('/payment-notices/{id}/confirm-manually', [AdminDashboardController::class, 'confirmPaymentNoticeManually']);
    Route::post('/bank-reconciliations/{id}/link-payment', [AdminDashboardController::class, 'reconcileManualPayment']);
    Route::post('/payment-notices/{id}/reject', [AdminDashboardController::class, 'rejectPaymentNotice']);

    Route::get('/hr', [AdminDashboardController::class, 'hr']);
    Route::get('/courses', [AdminDashboardController::class, 'courses']);
    Route::post('/courses/import-pack', [AdminDashboardController::class, 'importVisualPack']);

    Route::get('/reports', [AdminDashboardController::class, 'reports']);
    Route::post('/reports/ai-advisor', [AdminDashboardController::class, 'runAiAdvisor']);
    Route::get('/audit-logs', [AdminDashboardController::class, 'auditLogs']);

    Route::get('/institution', [AdminDashboardController::class, 'institution']);
    Route::get('/institution/invoice-print-contact', [AdminDashboardController::class, 'invoicePrintContact'])->name('admin.invoice-print-contact');
    Route::post('/institution/invoice-print-contact', [AdminDashboardController::class, 'updateInvoicePrintContact'])->name('admin.invoice-print-contact.store');
    Route::post('/roles/{code}', [AdminDashboardController::class, 'updateRole']);
});
