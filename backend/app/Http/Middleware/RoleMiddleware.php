<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces Role-Based Access Control (RBAC) on API routes.
 */
class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $erpUser = $request->attributes->get('erp_user');
        if (!$erpUser || !isset($erpUser['role'])) {
            return response()->json(['message' => 'يرجى تسجيل الدخول للمتابعة.'], 401);
        }

        if (!in_array($erpUser['role'], $allowedRoles, true)) {
            return response()->json([
                'message' => 'ليس لديك صلاحية لتنفيذ هذا الإجراء حسب دورك الوظيفي.',
            ], 403);
        }

        return $next($request);
    }
}
