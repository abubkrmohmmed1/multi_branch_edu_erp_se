<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\PeriodLockService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FiscalClosingController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $branch = $this->resolveScopedBranchId($request);
        $query = fn (string $table) => DB::table($table)
            ->join('branches', "{$table}.branch_id", '=', 'branches.id')
            ->when($branch !== null, fn ($q) => $q->where("{$table}.branch_id", $branch))
            ->select("{$table}.*", 'branches.name as branch_name')->orderByDesc("{$table}.id");

        return response()->json([
            'data' => $query('fiscal_closings')->get(), // Historical rollover records, not locks.
            'period_locks' => $query('financial_period_locks')->get(),
        ]);
    }

    public function closeYear(): JsonResponse
    {
        // The old operation posted outstanding receivables as if they were profit. Do not repeat it.
        return response()->json(['message' => 'أُوقف الترحيل القديم. استخدم قفل الفترة بعد المراجعة.'], 422);
    }

    public function lockPeriod(Request $request, PeriodLockService $locks): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'locked_through' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
            'reconciliations_reviewed' => ['required', 'accepted'],
        ]);
        $branch = (int) $input['branch_id'];
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $row = $locks->lock($branch, $input['locked_through'], (int) $request->attributes->get('erp_user')['id'], $input['reason']);

        return response()->json($row + ['message' => 'تم قفل الترحيل للفترة لهذا الفرع. لم يُنشأ قيد إقفال تلقائي.'], 201);
    }
}
