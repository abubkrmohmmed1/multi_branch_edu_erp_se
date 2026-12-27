<?php

namespace App\Http\Middleware;

use App\Services\PermissionCatalog;
use App\Services\StaffCredentials;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces strict Branch Isolation (Tenant Isolation) and attaches Role Permissions.
 */
class BranchIsolationMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if (!$bearer) {
            return response()->json(['message' => 'يرجى تسجيل الدخول للمتابعة.'], 401);
        }

        $tokenRecord = DB::table('api_tokens')
            ->where('token_hash', hash('sha256', $bearer))
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if (!$tokenRecord) {
            return response()->json(['message' => 'جلسة الدخول غير صالحة أو منتهية.'], 401);
        }

        $user = DB::table('users')->where('id', $tokenRecord->user_id)->first();
        if (!$user) {
            return response()->json(['message' => 'المستخدم غير موجود.'], 401);
        }

        if ((int) $tokenRecord->auth_version !== (int) $user->auth_version || StaffCredentials::expired($user)) {
            return response()->json(['message' => 'جلسة الدخول غير صالحة أو منتهية.'], 401);
        }
        $staffRoles = app(\App\Services\StaffRoles::class);
        $activeRole = $staffRoles->activeRole($user, $request->header('X-Active-Role'));
        $route = $request->route();
        $accountRoute = $route->named('api.auth.me', 'api.auth.change-password', 'api.auth.logout', 'api.auth.active-role');
        if (StaffCredentials::resetRequired($user) && ! $accountRoute) {
            return response()->json(['message' => 'لازم تعيّن كلمة مرور جديدة أولاً.'], 403);
        }
        if ($activeRole === 'teacher' && ! $accountRoute && ! $route->named('api.teacher.workspace', 'api.teacher.roster', 'api.teacher.tools.*', 'api.teacher.schedule.*', 'api.teacher.results.*', 'api.teacher.learning.*', 'api.teacher.cover.*', 'api.attendance-duty.*')) {
            return response()->json(['message' => 'الخدمة دي ما متاحة من مساحة المعلم.'], 403);
        }

        $requestedBranchId = $request->input('branch_id') ?? $request->header('X-Branch-Id');
        if ($user->role !== 'super_admin' && $user->branch_id !== null && $requestedBranchId !== null) {
            if ((int) $requestedBranchId !== (int) $user->branch_id) {
                return response()->json([
                    'message' => 'غير مصرح لك بالوصول إلى بيانات فرع آخر (عزل الأفرع مفعّل).',
                ], 403);
            }
        }

        $limited = $activeRole === 'teacher' || StaffCredentials::resetRequired($user);
        $branchName = ! $limited && $user->branch_id
            ? DB::table('branches')->where('id', $user->branch_id)->value('name')
            : null;

        $request->attributes->set('erp_user', [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $activeRole,
            'active_role' => $activeRole,
            'roles' => array_keys($staffRoles->switchableRoles($user)),
            'branch_id' => $limited ? null : $user->branch_id,
            'branch_name' => $branchName,
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'permissions' => StaffCredentials::resetRequired($user) ? [] : PermissionCatalog::permissionsForRole($activeRole),
        ]);

        $request->attributes->set('authenticated_user_record', $user);

        return $next($request);
    }
}
