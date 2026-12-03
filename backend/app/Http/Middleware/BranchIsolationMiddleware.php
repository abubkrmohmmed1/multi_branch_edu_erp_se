<?php

namespace App\Http\Middleware;

use App\Services\PermissionCatalog;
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

        $requestedBranchId = $request->input('branch_id') ?? $request->header('X-Branch-Id');
        if ($user->role !== 'super_admin' && $user->branch_id !== null && $requestedBranchId !== null) {
            if ((int) $requestedBranchId !== (int) $user->branch_id) {
                return response()->json([
                    'message' => 'غير مصرح لك بالوصول إلى بيانات فرع آخر (عزل الأفرع مفعّل).',
                ], 403);
            }
        }

        $branchName = $user->branch_id
            ? DB::table('branches')->where('id', $user->branch_id)->value('name')
            : null;

        $request->attributes->set('erp_user', [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'branch_id' => $user->branch_id,
            'branch_name' => $branchName,
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'permissions' => PermissionCatalog::permissionsForRole($user->role),
        ]);

        return $next($request);
    }
}
