<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fly terminates TLS before forwarding the request to the HTTP container.
        if ($this->app->environment('production') && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // إطار لوحة الإدارة واحد لكل الشاشات: الصفحات اللي بترجع بياناتها من خدمات أكاديمية
        // ما بتمرّر بيانات الإطار، فبنجهّزها هنا بدل ما كل شاشة تبني هيدرها.
        View::composer('admin.layout', function ($view): void {
            $data = $view->getData();
            if (array_key_exists('navVisibility', $data) && array_key_exists('adminUser', $data)) {
                return;
            }

            $userId = session('admin_user_id');
            $user = $userId ? DB::table('users')->where('id', $userId)->first() : null;
            if (! $user) {
                return;
            }

            $roles = app(\App\Services\StaffRoles::class);
            $activeRole = $roles->activeRole($user, session('admin_active_role'));
            $permissions = \App\Services\PermissionCatalog::permissionsForRole($activeRole);
            $addons = \App\Services\PermissionCatalog::addonFeatures();
            $isGlobal = in_array($user->role, ['super_admin', 'finance_manager'], true) && $user->branch_id === null;
            $branches = DB::table('branches')
                ->when(! $isGlobal && $user->branch_id !== null, fn ($query) => $query->where('id', $user->branch_id))
                ->orderBy('id')
                ->get();
            $sessionBranch = session('admin_branch_id');
            $selectedBranchId = ! $isGlobal && $user->branch_id !== null
                ? (int) $user->branch_id
                : ($sessionBranch ? (int) $sessionBranch : null);
            $selectedBranchName = $selectedBranchId !== null
                ? (string) ($branches->firstWhere('id', $selectedBranchId)->name ?? 'فرع #' . $selectedBranchId)
                : 'جميع الأفرع';

            $view->with([
                'adminUser' => $user,
                'activeRole' => $activeRole,
                'permissions' => $permissions,
                'addons' => $addons,
                'isGlobal' => $isGlobal,
                'switcherBranches' => $branches,
                'selectedBranchId' => $selectedBranchId,
                'selectedBranchName' => $selectedBranchName,
                'switchableRoles' => $roles->switchableRoles($user),
                'navVisibility' => \App\Support\AdminNav::forUser(request(), $user, $permissions, $addons, $selectedBranchId),
                'institution' => DB::table('institution_settings')->first(),
                'activeNav' => match (true) {
                    request()->routeIs('admin.supervisor-sections.*') => 'supervisor_sections',
                    request()->routeIs('admin.academic-cover.*') => 'academic_cover',
                    request()->routeIs('admin.academic-learning.*') => 'academic_learning',
                    request()->routeIs('admin.academic-results.*') => 'academic_results',
                    request()->routeIs('admin.attendance-duty.*') => 'attendance_duty',
                    default => null,
                },
            ]);
        });

        // Distinct rate limiter prefixes prevent cross-route ThrottleRequests signature collisions.
        RateLimiter::for('auth-login', function (Request $request) {
            return Limit::perMinute(10)->by('login|' . $request->ip());
        });

        RateLimiter::for('api-user', function (Request $request) {
            $erpUser = $request->attributes->get('erp_user');
            $key = $erpUser ? ('user|' . $erpUser['id']) : ('ip|' . $request->ip());
            return Limit::perMinute(120)->by('api|' . $key);
        });

        // Strict per-user AI rate limiters to prevent EDoS wallet/quota exhaustion.
        RateLimiter::for('ai-user', function (Request $request) {
            $erpUser = $request->attributes->get('erp_user');
            $key = $erpUser ? ('user|' . $erpUser['id']) : ('ip|' . $request->ip());

            return [
                Limit::perMinute(6)->by('ai-min|' . $key),
                Limit::perHour(30)->by('ai-hr|' . $key),
            ];
        });

        // صفحات المعلم بترندر من غير viewData، فمبدّل الأدوار ما كانش بيوصلها.
        // مشاركته هنا بتخلي كل صفحات المعلم تعرض المبدّل وتخلي الموظف يرجع لدوره التاني.
        View::composer(['admin.teacher-*', 'admin.classroom-teacher'], function ($view) {
            if ($view->offsetExists('switchableRoles')) {
                return;
            }
            $userId = (int) session('admin_user_id', 0);
            $user = $userId > 0 ? DB::table('users')->where('id', $userId)->first() : null;
            if (! $user) {
                return;
            }
            $roles = app(\App\Services\StaffRoles::class);
            $view->with([
                'adminUser' => $user,
                'activeRole' => $roles->activeRole($user, session('admin_active_role')),
                'switchableRoles' => $roles->switchableRoles($user),
            ]);
        });
    }
}
