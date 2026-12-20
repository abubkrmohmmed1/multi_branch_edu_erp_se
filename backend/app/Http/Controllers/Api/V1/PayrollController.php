<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\FinanceControlAccount;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\PeriodLockService;
use App\Services\FinancialSettingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function generate(Request $request, JournalPostingService $ledger, PeriodLockService $periods): JsonResponse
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

        $month = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $validated['payroll_month']);
        $firstDay = $month->startOfMonth()->toDateString();
        $accountingOn = $month->endOfMonth()->toDateString();
        if ($accountingOn > now()->toDateString()) {
            throw ValidationException::withMessages(['payroll_month' => 'لا يرحّل الاستحقاق قبل نهاية شهر الرواتب.']);
        }
        if ((float) ($validated['default_deduction'] ?? 0) > 0) {
            throw ValidationException::withMessages(['default_deduction' => 'لا يمكن ترحيل خصم غير مصنف. راجع نوع الاستقطاع قبل الاعتماد.']);
        }
        $branchId = (int) $validated['branch_id'];
        $result = DB::transaction(function () use ($validated, $branchId, $firstDay, $accountingOn, $ledger, $periods) {
            $branch = DB::table('branches')->where('id', $branchId)->lockForUpdate()->first();
            if (DB::table('payroll_runs')->where(['branch_id' => $branchId, 'payroll_month' => $validated['payroll_month']])->exists()) {
                throw ValidationException::withMessages(['payroll_month' => 'مسير رواتب هذا الشهر تم إنشاؤه مسبقاً لهذا الفرع.']);
            }
            $periods->assertPostingOpen($branchId, $accountingOn);
            $employees = DB::table('employees')->where(['branch_id' => $branchId, 'status' => 'active'])->where('hire_date', '<=', $accountingOn)->get();
            if ($employees->isEmpty()) {
                throw ValidationException::withMessages(['payroll_month' => 'لا يوجد موظفون نشطون بتاريخ استحقاق هذا الشهر.']);
            }
            if ($employees->contains(fn ($employee) => $employee->hire_date > $firstDay)) {
                throw ValidationException::withMessages(['payroll_month' => 'يوجد تعيين أثناء الشهر. لا ترحّل راتب شهر كامل قبل مراجعة الاستحقاق الجزئي.']);
            }
            $settings = FinancialSettingService::resolveForBranch($branchId);
            $currency = $settings['default_currency'] ?? $branch->currency_code ?? 'SDG';
            if ($employees->contains(fn ($employee) => $employee->currency_code !== $currency)) {
                throw ValidationException::withMessages(['payroll_month' => 'مسير الرواتب لا يجمع عملات مختلفة. راجع عملة رواتب الموظفين.']);
            }
            $extraAllowance = (float) ($validated['default_allowance'] ?? 0);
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

            $totalGross = $totalDeductions = $totalNet = $totalAbsence = $totalTax = $totalInsurance = 0;

            $runId = DB::table('payroll_runs')->insertGetId([
                'branch_id' => $validated['branch_id'],
                'payroll_month' => $validated['payroll_month'],
                'currency_code' => $currency, 'accounting_on' => $accountingOn,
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

                $grossCents = $this->cents($basic + $allowances);
                $taxCents = $this->cents($incomeTax);
                $insuranceCents = $this->cents($socialIns);
                $absenceCents = $this->cents($absenceDed);
                $deductions = $taxCents + $insuranceCents + $absenceCents;
                $net = $grossCents - $deductions;
                if ($net < 0) {
                    throw ValidationException::withMessages(['payroll_month' => 'الاستقطاعات تتجاوز المستحق لأحد الموظفين. راجع المسير قبل الترحيل.']);
                }
                $totalGross += $grossCents;
                $totalDeductions += $deductions;
                $totalNet += $net;
                $totalAbsence += $absenceCents;
                $totalTax += $taxCents;
                $totalInsurance += $insuranceCents;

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
                    'deductions' => PaymentAmount::decimal($deductions),
                    'net_salary' => PaymentAmount::decimal($net),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('payroll_runs')->where('id', $runId)->update([
                'total_gross' => $totalGross / 100,
                'total_deductions' => $totalDeductions / 100,
                'total_net' => $totalNet / 100,
                'updated_at' => now(),
            ]);

            $expense = $totalGross - $totalAbsence;
            if ($expense <= 0 || $expense > 999_999_999_999 || $totalGross > 999_999_999_999) {
                throw ValidationException::withMessages(['payroll_month' => 'إجمالي مسير الرواتب غير صالح للترحيل.']);
            }
            $lines = [['account_code' => '5100', 'debit' => PaymentAmount::decimal($expense)]];
            if ($totalNet > 0) {
                $lines[] = ['account_code' => '2200', 'credit' => PaymentAmount::decimal($totalNet)];
            }
            foreach ([FinanceControlAccount::PAYROLL_TAX => $totalTax, FinanceControlAccount::PAYROLL_INSURANCE => $totalInsurance] as $code => $amount) {
                if ($amount > 0) {
                    $lines[] = ['account_id' => FinanceControlAccount::require($branchId, (string) $code), 'credit' => PaymentAmount::decimal($amount)];
                }
            }
            $move = $ledger->postMove($branchId, 'PAY', 'entry', $accountingOn, $currency, $lines,
                'PAY-'.$validated['payroll_month'].'-'.$runId, 'employee');

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'payroll_generated',
                'entity_type' => 'payroll_run',
                'entity_id' => $runId,
                'payload' => json_encode([
                    'month' => $validated['payroll_month'], 'accounting_on' => $accountingOn, 'move_id' => $move,
                    'tax_cents' => $totalTax, 'insurance_cents' => $totalInsurance, 'absence_cents' => $totalAbsence,
                    'total_net' => $totalNet / 100,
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
                'total_gross' => $totalGross / 100,
                'total_deductions' => $totalDeductions / 100,
                'total_net' => $totalNet / 100,
                'currency_code' => $currency, 'accounting_on' => $accountingOn,
            ];
        }, 3);

        return response()->json($result, 201);
    }
    private function cents(float $value): int
    {
        $amount = PaymentAmount::cents(number_format($value, 2, '.', ''));
        if ($amount === null) {
            throw ValidationException::withMessages(['payroll_month' => 'قيمة غير صالحة في استحقاق أحد الموظفين.']);
        }

        return $amount;
    }
}
