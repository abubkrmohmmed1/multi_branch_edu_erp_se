<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait EnforcesBranchIsolation
{
    /**
     * Resolve the effective branch filter for list queries.
     * Non-super_admin users are strictly scoped to their own branch_id.
     */
    protected function resolveScopedBranchId(Request $request): ?int
    {
        $erpUser = $request->attributes->get('erp_user');
        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            return (int) $erpUser['branch_id'];
        }

        if ($request->filled('branch_id')) {
            return (int) $request->input('branch_id');
        }

        return null;
    }

    /**
     * Verify the authenticated user can act on the target branch_id.
     * Returns a 403 JsonResponse if unauthorized, or null when allowed.
     */
    protected function assertBranchAccess(Request $request, int $targetBranchId): ?JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            if ((int) $erpUser['branch_id'] !== $targetBranchId) {
                return response()->json([
                    'message' => 'غير مصرح لك بالوصول إلى بيانات فرع آخر (عزل الأفرع مفعّل).',
                ], 403);
            }
        }

        return null;
    }
}
