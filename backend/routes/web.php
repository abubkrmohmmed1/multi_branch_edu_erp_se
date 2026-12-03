<?php

use App\Http\Controllers\Web\AdminDashboardController;
use App\Http\Controllers\Web\ProviderConsoleController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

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
    Route::get('/payment-notices/{id}/receipt', [AdminDashboardController::class, 'paymentNoticeReceipt']);
    Route::post('/payment-notices/{id}/approve', [AdminDashboardController::class, 'approvePaymentNotice']);
    Route::post('/payment-notices/{id}/reject', [AdminDashboardController::class, 'rejectPaymentNotice']);

    Route::get('/hr', [AdminDashboardController::class, 'hr']);
    Route::get('/courses', [AdminDashboardController::class, 'courses']);

    Route::get('/reports', [AdminDashboardController::class, 'reports']);
    Route::post('/reports/ai-advisor', [AdminDashboardController::class, 'runAiAdvisor']);
    Route::get('/audit-logs', [AdminDashboardController::class, 'auditLogs']);

    Route::get('/institution', [AdminDashboardController::class, 'institution']);
    Route::post('/roles/{code}', [AdminDashboardController::class, 'updateRole']);
});
