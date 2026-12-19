<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\BankPaymentService;
use App\Services\Ai\GeminiProxyService;
use App\Services\PermissionCatalog;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportController extends Controller
{
    use EnforcesBranchIsolation;

    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->buildReportData($request));
    }

    public function aiInsights(Request $request, GeminiProxyService $gemini): JsonResponse
    {
        $report = $this->buildReportData($request);
        $erpUser = $request->attributes->get('erp_user');
        $roleCode = (string) ($erpUser['role'] ?? 'staff');
        $branchId = $report['scope']['branch_id'] ?? null;

        $fromDate = (string) $request->input('from_date', 'all');
        $toDate = (string) $request->input('to_date', 'all');
        $periodKey = mb_substr("{$fromDate}:{$toDate}:" . now()->format('Y-m-d'), 0, 80);

        // Zero-PII: strip generated_by and any student/staff names (e.g. overdue_invoices)
        $sections = $report['sections'];
        if (isset($sections['financial']['overdue_invoices'])) {
            unset($sections['financial']['overdue_invoices']);
        }
        $anonymizedKpis = [
            'scope' => $report['scope'],
            'available_sections' => $report['available_sections'],
            'sections' => $sections,
        ];

        $kpiHash = hash('sha256', json_encode($anonymizedKpis, JSON_UNESCAPED_UNICODE));

        $cacheQuery = DB::table('ai_report_insight_caches')
            ->where('role_code', $roleCode)
            ->where('period_key', $periodKey)
            ->where('kpi_hash', $kpiHash);
        if ($branchId === null) {
            $cacheQuery->whereNull('branch_id');
        } else {
            $cacheQuery->where('branch_id', $branchId);
        }
        $cached = $cacheQuery->first();

        $disclaimer = 'توصيات استرشادية مولدة بالذكاء الاصطناعي بناءً على مؤشرات رقمية مجهولة الهوية — القرار النهائي يخضع لمراجعة الإدارة المختصة.';

        if ($cached) {
            return response()->json([
                'cached' => true,
                'role_code' => $roleCode,
                'branch_id' => $branchId,
                'period_key' => $periodKey,
                'model' => $cached->model_name,
                'insights' => json_decode((string) $cached->payload_json, true),
                'disclaimer_ar' => $disclaimer,
            ]);
        }

        if (GeminiProxyService::isCircuitOpen()) {
            return response()->json(['message' => 'خدمة الذكاء الاصطناعي في وضع التهدئة المؤقتة، حاول بعد قليل.'], 503);
        }

        $settings = DB::table('institution_settings')->first();
        $reqLimit = (int) ($settings?->ai_monthly_request_limit ?? 100);
        $tokLimit = (int) ($settings?->ai_monthly_token_limit ?? 250000);
        $usageMonth = now()->format('Y-m');
        $estimatedTokens = 1200;

        $reserved = DB::transaction(function () use ($usageMonth, $reqLimit, $tokLimit, $estimatedTokens) {
            $usage = DB::table('ai_monthly_usages')
                ->where('usage_month', $usageMonth)
                ->where('pool', 'staff')
                ->lockForUpdate()
                ->first();
            if (!$usage) {
                DB::table('ai_monthly_usages')->insertOrIgnore([
                    'usage_month' => $usageMonth,
                    'pool' => 'staff',
                    'requests_used' => 0,
                    'tokens_used' => 0,
                    'visuals_used' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $usage = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'staff')
                    ->lockForUpdate()
                    ->first();
            }

            $enforceQuota = (bool) ($settings?->ai_enforce_monthly_quota ?? true);
            if ($enforceQuota && ((int) $usage->requests_used >= $reqLimit || ((int) $usage->tokens_used + $estimatedTokens) > $tokLimit)) {
                return false;
            }

            DB::table('ai_monthly_usages')->where('id', $usage->id)->update([
                'requests_used' => (int) $usage->requests_used + 1,
                'tokens_used' => (int) $usage->tokens_used + $estimatedTokens,
                'updated_at' => now(),
            ]);

            return true;
        });

        if (!$reserved) {
            return response()->json(['message' => 'تم استنفاد حصة الذكاء الاصطناعي الشهرية للموظفين.'], 429);
        }

        try {
            $res = $gemini->generateReportInsights($roleCode, $anonymizedKpis);
            $payload = $res['payload'] ?? $res;
            $modelName = $res['model'] ?? (string) config('services.gemini.model', 'gemini-flash-lite-latest');
            $actualTokens = (int) ($res['prompt_tokens'] ?? 0) + (int) ($res['output_tokens'] ?? 0);
            $tokenDelta = $actualTokens > 0 ? ($actualTokens - $estimatedTokens) : 0;

            DB::transaction(function () use ($branchId, $roleCode, $periodKey, $kpiHash, $payload, $modelName, $usageMonth, $tokenDelta) {
                DB::table('ai_report_insight_caches')->insertOrIgnore([
                    'branch_id' => $branchId,
                    'role_code' => $roleCode,
                    'period_key' => $periodKey,
                    'kpi_hash' => $kpiHash,
                    'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'model_name' => $modelName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($tokenDelta !== 0) {
                    $usage = DB::table('ai_monthly_usages')
                        ->where('usage_month', $usageMonth)
                        ->where('pool', 'staff')
                        ->lockForUpdate()
                        ->first();
                    if ($usage) {
                        DB::table('ai_monthly_usages')->where('id', $usage->id)->update([
                            'tokens_used' => max(0, (int) $usage->tokens_used + $tokenDelta),
                            'updated_at' => now(),
                        ]);
                    }
                }
            });

            return response()->json([
                'cached' => false,
                'role_code' => $roleCode,
                'branch_id' => $branchId,
                'period_key' => $periodKey,
                'model' => $modelName,
                'insights' => $payload,
                'disclaimer_ar' => $disclaimer,
            ]);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($usageMonth, $estimatedTokens) {
                $usage = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'staff')
                    ->lockForUpdate()
                    ->first();
                if ($usage) {
                    DB::table('ai_monthly_usages')->where('id', $usage->id)->update([
                        'requests_used' => max(0, (int) $usage->requests_used - 1),
                        'tokens_used' => max(0, (int) $usage->tokens_used - $estimatedTokens),
                        'updated_at' => now(),
                    ]);
                }
            });

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function export(Request $request): Response
    {
        $report = $this->buildReportData($request);
        $settings = DB::table('institution_settings')->first();
        $instName = htmlspecialchars((string) ($settings?->institution_name ?? 'المؤسسة التعليمية'), ENT_QUOTES, 'UTF-8');
        $logoUrl = trim((string) ($settings?->logo_url ?? ''));
        $logoHtml = $logoUrl !== '' && preg_match('/^(https?:\/\/|data:image\/(png|jpeg|jpg|webp|gif);base64,)/i', $logoUrl)
            ? '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" style="max-height:58px;max-width:100px;object-fit:contain;" />'
            : '';

        $scopeLabel = htmlspecialchars((string) $report['scope']['branch_label'], ENT_QUOTES, 'UTF-8');
        $generatedBy = htmlspecialchars((string) $report['generated_by']['name'], ENT_QUOTES, 'UTF-8');
        $generatedRole = htmlspecialchars((string) $report['generated_by']['role'], ENT_QUOTES, 'UTF-8');
        $generatedAt = htmlspecialchars((string) $report['generated_at'], ENT_QUOTES, 'UTF-8');

        $sectionsHtml = '';
        $sections = $report['sections'];

        if (isset($sections['financial'])) {
            $f = $sections['financial'];
            $sectionsHtml .= "<h2>التقرير المالي والمطابقة والتحصيل</h2><table><tr><th>إجمالي المفوتر</th><th>المحصل</th><th>المتبقي غير المسدد</th><th>نسبة التحصيل</th><th>إشعارات بنكك المعلقة</th></tr><tr><td>{$f['total_billed']}</td><td>{$f['total_collected']}</td><td>{$f['total_outstanding']}</td><td>{$f['collection_rate_percent']}%</td><td>{$f['notices']['pending']}</td></tr></table>";
        }
        if (isset($sections['academic'])) {
            $a = $sections['academic'];
            $sectionsHtml .= "<h2>التقرير الأكاديمي والحضور والامتحانات</h2><table><tr><th>إجمالي الطلاب</th><th>سجلات الحضور (حاضر)</th><th>سجلات الغياب</th><th>عدد الامتحانات</th><th>متوسط الدرجات</th></tr><tr><td>{$a['total_students']}</td><td>{$a['attendance']['present']}</td><td>{$a['attendance']['absent']}</td><td>{$a['exams_count']}</td><td>{$a['average_score_percent']}%</td></tr></table>";
        }
        if (isset($sections['hr_payroll'])) {
            $h = $sections['hr_payroll'];
            $sectionsHtml .= "<h2>تقرير الموارد البشرية والرواتب</h2><table><tr><th>الموظفون النشطون</th><th>الرواتب الأساسية الشهرية</th><th>صافي مسيرات الرواتب</th><th>حضور الموظفين</th><th>غياب الموظفين</th></tr><tr><td>{$h['active_employees']}</td><td>{$h['monthly_basic_payroll']}</td><td>{$h['total_payroll_net']}</td><td>{$h['attendance']['present']}</td><td>{$h['attendance']['absent']}</td></tr></table>";
        }
        if (isset($sections['operations'])) {
            $o = $sections['operations'];
            $sectionsHtml .= "<h2>تقرير المخازن والعهد والترحيل</h2><table><tr><th>أصناف منخفضة المخزون</th><th>العهد المسلمة حالياً</th><th>خطوط الترحيل</th></tr><tr><td>{$o['low_stock_count']}</td><td>{$o['open_custodies_count']}</td><td>{$o['transport_routes_count']}</td></tr></table>";
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8" />
<title>تقرير النظام — {$instName}</title>
<style>
  body { font-family: "Segoe UI", Tahoma, Arial, sans-serif; color: #0f172a; padding: 24px; line-height: 1.7; }
  .head { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0284c7; padding-bottom: 12px; margin-bottom: 18px; }
  h1 { margin: 0; font-size: 20px; }
  h2 { font-size: 16px; color: #0369a1; border-right: 4px solid #0284c7; padding-right: 8px; margin-top: 22px; }
  table { width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 13px; }
  th, td { border: 1px solid #cbd5e1; padding: 8px; text-align: center; }
  th { background: #f1f5f9; }
  @media print { .no-print { display: none; } }
</style>
</head>
<body>
  <div class="no-print" style="text-align:center;margin-bottom:14px;">
    <button onclick="window.print()" style="padding:8px 18px;background:#0284c7;color:#fff;border:none;border-radius:6px;cursor:pointer;">طباعة / حفظ كـ PDF</button>
  </div>
  <div class="head">
    <div>
      <h1>{$instName} — نظام التقارير التحليلية</h1>
      <div>النطاق: {$scopeLabel} • أُعد بواسطة: {$generatedBy} ({$generatedRole}) • التاريخ: {$generatedAt}</div>
    </div>
    <div>{$logoHtml}</div>
  </div>
  {$sectionsHtml}
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="stakeholder-report.html"',
        ]);
    }

    private function buildReportData(Request $request): array
    {
        $erpUser = $request->attributes->get('erp_user');
        $perms = $erpUser['permissions'] ?? [];
        $addons = PermissionCatalog::addonFeatures();

        $scopedBranchId = $this->resolveScopedBranchId($request);
        if ($scopedBranchId === null && $request->filled('branch_id')) {
            $scopedBranchId = (int) $request->input('branch_id');
        }

        $branchLabel = $scopedBranchId !== null
            ? (string) (DB::table('branches')->where('id', $scopedBranchId)->value('name') ?? "فرع #{$scopedBranchId}")
            : 'جميع الأفرع (الإدارة العليا)';

        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        $sections = [];

        $canFinance = count(array_intersect($perms, ['invoices.view', 'invoices.manage', 'payments.reconcile', 'fees.manage'])) > 0;
        $canAcademic = count(array_intersect($perms, ['attendance.manage', 'exams.manage', 'exams.print', 'courses.manage'])) > 0;
        $canHr = !empty($addons['hr_payroll']) && count(array_intersect($perms, ['hr.manage', 'hr.attendance', 'payroll.manage'])) > 0;
        $canOperations = (!empty($addons['inventory']) && in_array('inventory.manage', $perms, true))
            || (!empty($addons['transport']) && in_array('transport.manage', $perms, true));

        // Executive summary (visible according to scope & caller permissions)
        $branchesCount = $scopedBranchId !== null
            ? 1
            : DB::table('branches')->where('is_active', true)->count();

        $studentsCountQuery = DB::table('students')->where('status', 'active');
        if ($scopedBranchId !== null) {
            $studentsCountQuery->where('branch_id', $scopedBranchId);
        }

        $sections['executive_summary'] = [
            'branches_count' => $branchesCount,
            'active_students' => $canAcademic || $canFinance ? $studentsCountQuery->count() : null,
        ];

        if ($canFinance) {
            $invQuery = DB::table('invoices')->where(fn ($q) => $q->whereNull('state')->orWhere('state', '!=', 'draft'));
            $payQuery = DB::table('payments');
            $noticeQuery = DB::table('payment_notices');
            $bankQuery = DB::table('bank_statements')->whereNull('excluded_at');

            if ($scopedBranchId !== null) {
                $invQuery->where('branch_id', $scopedBranchId);
                $payQuery->where('payments.branch_id', $scopedBranchId);
                $noticeQuery->where('branch_id', $scopedBranchId);
                $bankQuery->where('branch_id', $scopedBranchId);
            }
            if ($fromDate) {
                $invQuery->whereDate('created_at', '>=', $fromDate);
                $payQuery->whereDate('payments.paid_at', '>=', $fromDate);
            }
            if ($toDate) {
                $invQuery->whereDate('created_at', '<=', $toDate);
                $payQuery->whereDate('payments.paid_at', '<=', $toDate);
            }

            $totals = (clone $invQuery)->selectRaw('COALESCE(SUM(net_amount),0) as billed, COALESCE(SUM(paid_amount),0) as collected')->first();
            $billed = round((float) ($totals->billed ?? 0), 2);
            $collected = round((float) ($totals->collected ?? 0), 2);
            $outstanding = max(0, round($billed - $collected, 2));
            $collectionRate = $billed > 0 ? round(($collected / $billed) * 100, 1) : 0.0;

            $byChannel = (clone $payQuery)
                ->join('invoices as payment_invoices', 'payment_invoices.id', '=', 'payments.invoice_id')
                ->selectRaw('payments.payment_channel, payment_invoices.currency_code, COALESCE(SUM(payments.amount),0) as total, COUNT(*) as tx_count')
                ->groupBy('payments.payment_channel', 'payment_invoices.currency_code')
                ->get();
            // Gross receipts and invoice allocation are different when credits or credit notes exist.
            $creditsByCurrency = DB::table('student_credit_entries')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                ->selectRaw('currency_code, COALESCE(SUM(available_amount),0) as unallocated_credit')
                ->groupBy('currency_code')->get();

            $overdueInvoices = DB::table('invoices')
                ->join('students', 'invoices.student_id', '=', 'students.id')
                ->join('branches', 'invoices.branch_id', '=', 'branches.id')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('invoices.branch_id', $scopedBranchId))
                ->where(fn ($q) => $q->whereNull('invoices.state')->orWhere('invoices.state', '!=', 'draft'))
                ->where('invoices.status', '!=', 'paid')
                ->select(
                    'invoices.id',
                    'invoices.invoice_number',
                    'invoices.net_amount',
                    'invoices.paid_amount',
                    'invoices.currency_code',
                    'invoices.due_date',
                    'students.full_name as student_name',
                    'branches.name as branch_name'
                )
                ->orderBy('invoices.due_date')
                ->limit(15)
                ->get();

            $branchBreakdown = [];
            if ($scopedBranchId === null) {
                $branchBreakdown = DB::table('branches')
                    ->leftJoin('invoices', fn ($join) => $join->on('branches.id', '=', 'invoices.branch_id')
                        ->where(fn ($q) => $q->whereNull('invoices.state')->orWhere('invoices.state', '!=', 'draft')))
                    ->selectRaw('branches.id as branch_id, branches.name as branch_name, branches.currency_code, COALESCE(SUM(invoices.net_amount),0) as billed, COALESCE(SUM(invoices.paid_amount),0) as collected')
                    ->groupBy('branches.id', 'branches.name', 'branches.currency_code')
                    ->get();
            }

            $currencyTotals = collect($branchBreakdown)
                ->groupBy('currency_code')
                ->map(function ($rows, $currency) {
                    $b = round((float) $rows->sum('billed'), 2);
                    $c = round((float) $rows->sum('collected'), 2);
                    return [
                        'currency_code' => $currency,
                        'total_billed' => $b,
                        'total_collected' => $c,
                        'total_outstanding' => max(0, round($b - $c, 2)),
                    ];
                })
                ->values();

            $statementRows = $bankQuery->get();
            $legacyMatches = $statementRows->where('match_status', 'matched')->whereNull('confirmed_at')->count();
            $reconciliations = BankPaymentService::summarize(app(BankPaymentService::class)->classify($statementRows));

            $sections['financial'] = [
                'total_billed' => $billed,
                'total_collected' => $collected,
                'total_outstanding' => $outstanding,
                'collection_rate_percent' => $collectionRate,
                'currency_totals' => $currencyTotals,
                'invoices_status' => [
                    'paid' => (clone $invQuery)->where('status', 'paid')->count(),
                    'partial' => (clone $invQuery)->where('status', 'partial')->count(),
                    'unpaid' => (clone $invQuery)->where('status', 'unpaid')->count(),
                ],
                'payments_by_channel' => $byChannel,
                'student_credit_available_by_currency' => $creditsByCurrency,
                'notices' => [
                    'pending' => (clone $noticeQuery)->where('status', 'pending')->count(),
                    'approved' => (clone $noticeQuery)->where('status', 'approved')->count(),
                    'rejected' => (clone $noticeQuery)->where('status', 'rejected')->count(),
                ],
                'reconciliations' => $reconciliations + [
                    'legacy_review' => $legacyMatches,
                    'manual_awaiting_statement' => BankPaymentService::unlinkedManualNotices()
                        ->when($scopedBranchId !== null, fn ($q) => $q->where('notices.branch_id', $scopedBranchId))->count(),
                ],
                'branch_breakdown' => $branchBreakdown,
                'overdue_invoices' => $overdueInvoices,
            ];

            if (Schema::hasTable('account_move_lines') && Schema::hasTable('account_accounts')) {
                $sections['financial']['trial_balance'] = DB::table('account_move_lines')
                    ->join('account_accounts', 'account_move_lines.account_id', '=', 'account_accounts.id')
                    ->when($scopedBranchId !== null, fn ($q) => $q->where('account_move_lines.branch_id', $scopedBranchId))
                    ->selectRaw('account_accounts.code, account_accounts.name, SUM(account_move_lines.debit) as debit, SUM(account_move_lines.credit) as credit, SUM(account_move_lines.balance) as balance')
                    ->groupBy('account_accounts.id', 'account_accounts.code', 'account_accounts.name')
                    ->orderBy('account_accounts.code')
                    ->get();
            }
            $sections['executive_summary']['collection_rate_percent'] = $collectionRate;
        }

        if ($canAcademic) {
            $gradeDist = DB::table('students')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                ->where('status', 'active')
                ->selectRaw('grade_level, COUNT(*) as count')
                ->groupBy('grade_level')
                ->get();

            $attQuery = DB::table('attendances')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId));
            if ($fromDate) {
                $attQuery->whereDate('attendance_date', '>=', $fromDate);
            }
            if ($toDate) {
                $attQuery->whereDate('attendance_date', '<=', $toDate);
            }

            $examsCount = DB::table('exams')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                ->count();

            $gradeStats = DB::table('exam_grades')
                ->join('exams', 'exam_grades.exam_id', '=', 'exams.id')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('exam_grades.branch_id', $scopedBranchId))
                ->selectRaw('COUNT(*) as graded_count, COALESCE(AVG((exam_grades.score * 100.0) / NULLIF(exams.max_score, 0)), 0) as avg_percent')
                ->first();

            $sections['academic'] = [
                'total_students' => $studentsCountQuery->count(),
                'students_by_grade' => $gradeDist,
                'attendance' => [
                    'present' => (clone $attQuery)->where('status', 'present')->count(),
                    'absent' => (clone $attQuery)->where('status', 'absent')->count(),
                    'late' => (clone $attQuery)->where('status', 'late')->count(),
                    'excused' => (clone $attQuery)->where('status', 'excused')->count(),
                ],
                'exams_count' => $examsCount,
                'graded_entries_count' => (int) ($gradeStats->graded_count ?? 0),
                'average_score_percent' => round((float) ($gradeStats->avg_percent ?? 0), 1),
            ];
        }

        if ($canHr) {
            $empQuery = DB::table('employees')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                ->where('status', 'active');

            $empStats = (clone $empQuery)->selectRaw('COUNT(*) as emp_count, COALESCE(SUM(basic_salary),0) as basic_sum')->first();

            $payrollStats = DB::table('payroll_runs')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                ->selectRaw('COUNT(*) as runs_count, COALESCE(SUM(total_gross),0) as gross_sum, COALESCE(SUM(total_deductions),0) as ded_sum, COALESCE(SUM(total_net),0) as net_sum')
                ->first();

            $empAttQuery = DB::table('employee_attendances')
                ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId));

            $sections['hr_payroll'] = [
                'active_employees' => (int) ($empStats->emp_count ?? 0),
                'monthly_basic_payroll' => round((float) ($empStats->basic_sum ?? 0), 2),
                'payroll_runs_count' => (int) ($payrollStats->runs_count ?? 0),
                'total_payroll_gross' => round((float) ($payrollStats->gross_sum ?? 0), 2),
                'total_payroll_deductions' => round((float) ($payrollStats->ded_sum ?? 0), 2),
                'total_payroll_net' => round((float) ($payrollStats->net_sum ?? 0), 2),
                'attendance' => [
                    'present' => (clone $empAttQuery)->where('status', 'present')->count(),
                    'late' => (clone $empAttQuery)->where('status', 'late')->count(),
                    'absent' => (clone $empAttQuery)->where('status', 'absent')->count(),
                    'on_leave' => (clone $empAttQuery)->where('status', 'on_leave')->count(),
                ],
            ];
            $sections['executive_summary']['active_employees'] = (int) ($empStats->emp_count ?? 0);
        }

        if ($canOperations) {
            $lowStockItems = !empty($addons['inventory']) && in_array('inventory.manage', $perms, true)
                ? DB::table('inventory_items')
                    ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                    ->whereColumn('quantity_on_hand', '<=', 'min_threshold')
                    ->get(['id', 'name', 'sku', 'quantity_on_hand', 'min_threshold'])
                : collect();

            $openCustodies = !empty($addons['inventory']) && in_array('inventory.manage', $perms, true)
                ? DB::table('asset_custodies')
                    ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                    ->where('status', 'assigned')
                    ->count()
                : 0;

            $routesCount = !empty($addons['transport']) && in_array('transport.manage', $perms, true)
                ? DB::table('transport_routes')
                    ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
                    ->count()
                : 0;

            $sections['operations'] = [
                'low_stock_count' => $lowStockItems->count(),
                'low_stock_items' => $lowStockItems,
                'open_custodies_count' => $openCustodies,
                'transport_routes_count' => $routesCount,
            ];
        }

        return [
            'generated_at' => now()->toDateTimeString(),
            'generated_by' => [
                'id' => $erpUser['id'] ?? null,
                'name' => $erpUser['name'] ?? '',
                'role' => $erpUser['role'] ?? '',
            ],
            'scope' => [
                'branch_id' => $scopedBranchId,
                'branch_label' => $branchLabel,
                'is_global' => ($erpUser['role'] ?? '') === 'super_admin' || ($erpUser['branch_id'] ?? null) === null,
            ],
            'available_sections' => array_keys($sections),
            'sections' => $sections,
        ];
    }
}
