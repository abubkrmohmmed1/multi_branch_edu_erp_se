<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\JournalPostingService;
use App\Services\FinancialSettingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

    public function generate(Request $request, JournalPostingService $ledger): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'payroll_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'default_allowance' => ['nullable', 'numeric', 'min:0'],
            'default_deduction' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $exists = DB::table('payroll_runs')
            ->where('branch_id', $validated['branch_id'])
            ->where('payroll_month', $validated['payroll_month'])
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'مسير رواتب هذا الشهر تم إنشاؤه مسبقاً لهذا الفرع.'], 422);
        }

        $branch = DB::table('branches')->where('id', $validated['branch_id'])->first();
        $employees = DB::table('employees')
            ->where('branch_id', $validated['branch_id'])
            ->where('status', 'active')
            ->get();

        if ($employees->isEmpty()) {
            return response()->json(['message' => 'لا يوجد موظفون نشطون في هذا الفرع.'], 422);
        }

        $settings = FinancialSettingService::resolveForBranch((int) $validated['branch_id']);

        $result = DB::transaction(function () use ($validated, $branch, $employees, $settings, $ledger) {
            $extraAllowance = (float) ($validated['default_allowance'] ?? 0);
            $extraDeduction = (float) ($validated['default_deduction'] ?? 0);
            $housingPct = (float) ($settings['payroll_housing_allowance_percent'] ?? 0);
            $transportFixed = (float) ($settings['payroll_transport_allowance_fixed'] ?? 0);
            $socialPct = (float) ($settings['payroll_social_insurance_percent'] ?? 0);
            $taxPct = (float) ($settings['payroll_income_tax_percent'] ?? 0);
            $absencePenaltyPct = (float) ($settings['payroll_absence_day_deduction_percent'] ?? 100);
            $workingDays = max(1, (int) ($settings['payroll_working_days_per_month'] ?? 30));
            $autoDeductAbsences = (bool) ($settings['auto_deduct_absences_in_payroll'] ?? true);

            $absenceCounts = [];
            if ($autoDeductAbsences) {
                $monthStart = \Carbon\Carbon::createFromFormat('Y-m', $validated['payroll_month'])->startOfMonth()->toDateString();
                $monthEnd = \Carbon\Carbon::createFromFormat('Y-m', $validated['payroll_month'])->endOfMonth()->toDateString();
                $absenceCounts = DB::table('employee_attendances')
                    ->where('branch_id', $validated['branch_id'])
                    ->where('status', 'absent')
                    ->whereBetween('attendance_date', [$monthStart, $monthEnd])
                    ->selectRaw('employee_id, COUNT(*) as days_absent')
                    ->groupBy('employee_id')
                    ->pluck('days_absent', 'employee_id')
                    ->all();
            }

            $totalGross = 0.0;
            $totalDeductions = 0.0;
            $totalNet = 0.0;

            $runId = DB::table('payroll_runs')->insertGetId([
                'branch_id' => $validated['branch_id'],
                'payroll_month' => $validated['payroll_month'],
                'currency_code' => $settings['default_currency'] ?? $branch->currency_code ?? 'SDG',
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($employees as $emp) {
                $basic = (float) $emp->basic_salary;
                $housing = round($basic * ($housingPct / 100), 2);
                $transport = round($transportFixed, 2);
                $allowances = round($housing + $transport + $extraAllowance, 2);

                $socialIns = round($basic * ($socialPct / 100), 2);
                $incomeTax = round(($basic + $allowances) * ($taxPct / 100), 2);
                $absentDays = (int) ($absenceCounts[$emp->id] ?? 0);
                $dailyRate = $basic / $workingDays;
                $absenceDed = round($absentDays * $dailyRate * ($absencePenaltyPct / 100), 2);

                $deductions = round($socialIns + $incomeTax + $absenceDed + $extraDeduction, 2);
                $net = max(0, round($basic + $allowances - $deductions, 2));

                $totalGross += ($basic + $allowances);
                $totalDeductions += $deductions;
                $totalNet += $net;

                DB::table('payroll_items')->insert([
                    'payroll_run_id' => $runId,
                    'employee_id' => $emp->id,
                    'basic_salary' => $basic,
                    'housing_allowance' => $housing,
                    'transport_allowance' => $transport,
                    'allowances' => $allowances,
                    'social_insurance_deduction' => $socialIns,
                    'tax_deduction' => $incomeTax,
                    'absence_days' => $absentDays,
                    'absence_deduction' => $absenceDed,
                    'deductions' => $deductions,
                    'net_salary' => $net,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('payroll_runs')->where('id', $runId)->update([
                'total_gross' => round($totalGross, 2),
                'total_deductions' => round($totalDeductions, 2),
                'total_net' => round($totalNet, 2),
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('account_moves')) {
                $currencyCode = $settings['default_currency'] ?? $branch->currency_code ?? 'SDG';
                $ledger->postPayrollMove(
                    (int) $validated['branch_id'],
                    round($totalGross, 2),
                    now()->toDateString(),
                    $currencyCode,
                    'PAY-' . $validated['payroll_month'] . '-' . $runId
                );
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'payroll_generated',
                'entity_type' => 'payroll_run',
                'entity_id' => $runId,
                'payload' => json_encode([
                    'month' => $validated['payroll_month'],
                    'total_net' => round($totalNet, 2),
                    'applied_policy' => [
                        'housing_pct' => $housingPct,
                        'social_pct' => $socialPct,
                        'tax_pct' => $taxPct,
                    ],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'id' => $runId,
                'payroll_month' => $validated['payroll_month'],
                'employees_count' => $employees->count(),
                'total_gross' => round($totalGross, 2),
                'total_deductions' => round($totalDeductions, 2),
                'total_net' => round($totalNet, 2),
                'currency_code' => $settings['default_currency'] ?? $branch->currency_code ?? 'SDG',
            ];
        });

        return response()->json($result, 201);
    }
}
