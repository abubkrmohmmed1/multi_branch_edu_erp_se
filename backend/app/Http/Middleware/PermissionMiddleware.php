<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces customizable granular permissions per role from erp_roles.
 */
class PermissionMiddleware
{
    public function handle(Request $request, Closure $next, string ...$requiredPermissions): Response
    {
        $erpUser = $request->attributes->get('erp_user');
        if (!$erpUser) {
            return response()->json(['message' => 'يرجى تسجيل الدخول للمتابعة.'], 401);
        }

        $userPermissions = $erpUser['permissions'] ?? [];
        foreach ($requiredPermissions as $perm) {
            if (in_array($perm, $userPermissions, true)) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => 'ليس لديك صلاحية لتنفيذ هذا الإجراء حسب إعدادات الدور في المؤسسة.',
        ], 403);
    }
}
