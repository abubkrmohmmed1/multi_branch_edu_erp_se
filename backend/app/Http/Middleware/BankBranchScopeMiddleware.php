<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class BankBranchScopeMiddleware
{
    public function handle(Request $request, Closure $next, ?string $recordTable = null): Response
    {
        $actor = $request->attributes->get('erp_user');
        $assigned = $actor['branch_id'] ?? null;
        if ($assigned === null && ! in_array($actor['role'] ?? null, ['finance_manager', 'super_admin'], true)) {
            return response()->json(['message' => 'حسابك غير مرتبط بفرع للمطابقة البنكية.'], 403);
        }
        $requested = $request->input('branch_id') ?? $request->header('X-Branch-Id');
        $branch = filter_var($requested ?? $assigned, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($branch === false || ! DB::table('branches')->where('id', $branch)->exists()) {
            return response()->json(['message' => 'اختر فرعاً محدداً للمطابقة البنكية.'], 422);
        }
        if ($assigned !== null && $branch !== (int) $assigned) {
            return response()->json(['message' => 'غير مصرح لك بالمطابقة البنكية في فرع آخر.'], 403);
        }
        if ($recordTable !== null) {
            $targetBranch = DB::table($recordTable)->where('id', $request->route('id'))->value('branch_id');
            if ($targetBranch === null) {
                return response()->json(['message' => 'سجل المطابقة البنكية غير موجود.'], 404);
            }
            if ((int) $targetBranch !== $branch) {
                return response()->json(['message' => 'سجل المطابقة البنكية لا يتبع للفرع المحدد.'], 403);
            }
        }
        $request->attributes->set('bank_branch_id', $branch);

        return $next($request);
    }
}
