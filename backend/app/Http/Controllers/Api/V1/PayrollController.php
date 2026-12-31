<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payroll\PayrollRunner;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayrollController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('payroll_runs')
            ->join('branches', 'payroll_runs.branch_id', '=', 'branches.id')
            ->select('payroll_runs.*', 'branches.name as branch_name');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('payroll_runs.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderByDesc('payroll_runs.id')->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $run = DB::table('payroll_runs')
            ->join('branches', 'payroll_runs.branch_id', '=', 'branches.id')
            ->select('payroll_runs.*', 'branches.name as branch_name')
            ->where('payroll_runs.id', $id)
            ->first();

        if (!$run) {
            return response()->json(['message' => 'مسير الرواتب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $run->branch_id)) {
            return $deny;
        }

        $items = DB::table('payroll_items')
            ->join('employees', 'payroll_items.employee_id', '=', 'employees.id')
            ->select(
                'payroll_items.*',
                'employees.full_name',
                'employees.employee_code',
                'employees.job_title'
            )
            ->where('payroll_items.payroll_run_id', $run->id)
            ->orderBy('employees.full_name')
            ->get();

        return response()->json([
            'run' => $run,
            'items' => $items,
        ]);
    }

    public function generate(Request $request, PayrollRunner $runner): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'payroll_month' => ['required', 'date_format:Y-m'],
            'default_allowance' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'default_deduction' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $result = $runner->generate(
            (int) $validated['branch_id'],
            (string) $validated['payroll_month'],
            (float) ($validated['default_allowance'] ?? 0),
            (float) ($validated['default_deduction'] ?? 0),
        );

        return response()->json($result, 201);
    }
}
