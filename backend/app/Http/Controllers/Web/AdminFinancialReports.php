<?php

namespace App\Http\Controllers\Web;

use App\Services\Accounting\ArabicLedgerSpreadsheet;
use App\Services\Accounting\FinancialLedgerReport as Ledger;
use App\Services\Accounting\OperatingExpenseService as Expenses;
use App\Services\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait AdminFinancialReports
{
    public const FINANCIAL_REPORT_TABS = ['trial' => 'ميزان المراجعة', 'statement' => 'كشف الحساب', 'income' => 'قائمة الدخل', 'position' => 'قائمة المركز المالي'];

    public const LEDGER_COVERAGE_LABELS = ['legacy' => 'ترحيلات قديمة للأرصدة تحتاج مراجعة', 'invoices' => 'فواتير طلاب بلا قيد صالح', 'payments' => 'قبوض طلاب بلا قيد صالح',
        'invoiceAdjustments' => 'تعديلات فواتير بلا قيد صالح', 'payroll' => 'مسيرات رواتب بلا قيد مطابق للفترة والاستقطاعات', 'revenue' => 'إيرادات أخرى بلا قيد صالح', 'expenses' => 'مستندات مصروفات بلا قيد صالح', 'settlements' => 'تسديدات موردين بلا قيد صالح',
        'taxLegacy' => 'فواتير ضريبية قديمة تتطلب مراجعة قيد الضريبة', 'bankDates' => 'تواريخ كشف بنك تخالف تاريخ القيد عند حد الفترة'];

    public function financialLedgerReports(Request $request, Ledger $ledger, ArabicLedgerSpreadsheet $excel): View|RedirectResponse|BinaryFileResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canReadFinancialLedger($user), 403);
        $scope = $request->validate(['branch_id' => ['nullable', 'integer', 'min:1']]);
        if (isset($scope['branch_id'])) {
            $this->assertBranchAccess($user, (int) $scope['branch_id']);
            abort_unless(DB::table('branches')->where('id', $scope['branch_id'])->exists(), 404);
        }
        $branchId = $this->resolveEffectiveBranchId($request, $user);
        $branch = $branchId === null ? null : DB::table('branches')->where('id', $branchId)->firstOrFail();
        $currencies = $branch ? Ledger::currencies($branchId, $branch->currency_code) : [];
        $input = $request->validate([
            'view' => ['nullable', Rule::in(array_keys(self::FINANCIAL_REPORT_TABS))],
            'currency' => ['nullable', Rule::in($currencies)], 'account_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'required_with:to,compare_from,compare_to', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['nullable', 'required_with:from,compare_from,compare_to', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'compare_from' => ['nullable', 'required_with:compare_to', 'date_format:Y-m-d', 'before:from'],
            'compare_to' => ['nullable', 'required_with:compare_from', 'date_format:Y-m-d', 'after_or_equal:compare_from', 'before:from'],
            'line_page' => ['nullable', 'integer', 'min:1', 'max:100000'], 'export' => ['nullable', 'in:xlsx'],
        ]);
        $input = array_replace(['view' => 'trial', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString(), 'line_page' => 1], array_filter($input, fn ($value) => $value !== null));
        $tab = $input['view'];
        $account = null;
        $accounts = collect();
        $data = null;
        $links = [];
        $export = ($input['export'] ?? '') === 'xlsx';
        if ($branch !== null) {
            $input['branch_id'] = $branchId;
            $input['currency'] ??= in_array($branch->currency_code, $currencies, true) ? $branch->currency_code : ($currencies[0] ?? null);
            abort_if($input['currency'] === null, 422, 'لا توجد عملة صحيحة للفرع.');
            if ($tab === 'statement') {
                $accounts = DB::table('account_accounts')->where('branch_id', $branchId)->orderBy('code')->get(['id', 'code', 'name']);
                foreach ($accounts as $option) {
                    $option->name = Ledger::accountLabel($option->code, $option->name);
                }
                if (isset($input['account_id'])) {
                    $account = $accounts->firstWhere('id', $input['account_id']);
                    abort_unless($account, 404);
                }
            }
            $data = $ledger->build($branchId, $input['currency'], $input, $account ? (int) $account->id : null, $export);
            if ($tab === 'statement' && $account && $data['valid'] && ! $export) {
                $links = $this->financialSources($user, $branchId, array_unique(array_column($data['statement'], 'move_id')));
            }
        }
        $sheetReady = $data && $data['statements_available'] && ($tab !== 'income' || $data['income_needs_review'] === 0);
        if ($export) {
            abort_unless($data && $data['valid'] && $data['seen_posted'] > 0, 422, 'تعذر تصدير هذا النطاق. راجع الفرع وعملة التقرير وحالة القيود.');
            abort_if(in_array($tab, ['income', 'position'], true) && ! $sheetReady, 422, 'لا يمكن تصدير قائمة فيها فجوات غير مراجعة.');
            abort_if($tab === 'statement' && (! $account || $data['statement_count'] > Ledger::EXPORT_LIMIT), 422, 'اختر الحساب وضيّق الفترة قبل تصدير الكشف.');
            $rows = $this->financialSheetRows($tab, $input, $branch, $data, $account);

            return response()->download($excel->download($rows), 'financial-report-'.$tab.'-'.$input['currency'].'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
        }
        $printReady = $data && $data['valid'] && $data['seen_posted'] > 0
            && (! in_array($tab, ['income', 'position'], true) || $sheetReady)
            && ($tab !== 'statement' || $account);
        $exportReady = $printReady && ($tab !== 'statement' || $data['statement_count'] <= Ledger::EXPORT_LIMIT);

        return view('admin.financial-ledger', $this->viewData($request, $user, 'reports', [
            'tabs' => self::FINANCIAL_REPORT_TABS, 'diagnostics' => self::LEDGER_COVERAGE_LABELS, 'tab' => $tab, 'branch' => $branch,
            'currencies' => $currencies, 'filters' => $input, 'data' => $data, 'accounts' => $accounts, 'account' => $account,
            'sourceLinks' => $links, 'exportReady' => $exportReady, 'sheetReady' => $sheetReady, 'printReady' => $printReady,
        ]));
    }

    private function canReadFinancialLedger(object $user): bool
    {
        $permissions = PermissionCatalog::permissionsForRole($this->activeStaffRole($user));

        return ($user->branch_id !== null || $this->isGlobalScope($user)) && in_array('reports.view', $permissions, true)
            && in_array('payments.reconcile', $permissions, true) && Ledger::ready();
    }

    private function financialSources(object $user, int $branch, array $moveIds): array
    {
        if ($moveIds === []) {
            return [];
        }
        $links = [];
        if ($this->canViewInvoices($user)) {
            foreach (['invoices', 'invoice_credit_notes', 'annual_invoice_items', 'payments'] as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $id = $table === 'invoices' ? 'id' : 'invoice_id';
                foreach (DB::table($table)->where('branch_id', $branch)->whereIn('move_id', $moveIds)->pluck($id, 'move_id') as $m => $invoice) {
                    $links[$m] = route('admin.invoices.show', ['id' => $invoice]);
                }
            }
        }
        if ($this->canRecordOtherRevenue($user)) {
            foreach (['other_revenue_receipts' => 'id', 'other_revenue_corrections' => 'receipt_id'] as $table => $id) {
                $q = DB::table($table.' as src');
                if ($table === 'other_revenue_corrections') {
                    $q->join('other_revenue_receipts as receipt', 'receipt.id', '=', 'src.receipt_id')->where('receipt.branch_id', $branch);
                } else {
                    $q->where('src.branch_id', $branch);
                }
                foreach ($q->whereIn('src.move_id', $moveIds)->pluck('src.'.$id, 'src.move_id') as $m => $receipt) {
                    $links[$m] = route('admin.other-revenue.show', ['id' => $receipt]);
                }
            }
        }
        if ($this->expenseCanEnter($user)) {
            foreach ([Expenses::DOCS => ['move_id', 'reversal_move_id'], Expenses::PAY => ['move_id']] as $table => $fields) {
                $id = $table === Expenses::DOCS ? 'id' : 'document_id';
                foreach ($fields as $field) {
                    foreach (DB::table($table)->where('branch_id', $branch)->whereIn($field, $moveIds)->pluck($id, $field) as $m => $doc) {
                        $links[$m] = route('admin.expenses.show', ['id' => $doc]);
                    }
                }
            }
        }

        return $links;
    }

    private function financialSheetRows(string $tab, array $input, object $branch, array $data, ?object $account): array
    {
        $rows = [[self::FINANCIAL_REPORT_TABS[$tab]], ['الفرع', $branch->name, 'العملة', $input['currency']],
            ['من', $input['from'], 'إلى', $input['to']], ['الأساس', 'قيود مرحّلة فقط؛ تقرير تشغيلي غير معتمد للقوائم النظامية']];
        if ($data['comparison'] && in_array($tab, ['income', 'position'], true)) {
            $rows[] = ['المقارنة من', $input['compare_from'], 'إلى', $input['compare_to']];
        }
        foreach ($data['coverage'] as $key => $count) {
            if ($count > 0) {
                $rows[] = ['تنبيه: '.self::LEDGER_COVERAGE_LABELS[$key], (string) $count];
            }
        }
        if ($data['unknown'] !== []) {
            $rows[] = ['تنبيه: حسابات غير مصنفة في القوائم', implode('، ', $data['unknown'])];
        }
        $rows[] = [];
        if ($tab === 'trial') {
            $rows[] = ['الرمز', 'الحساب', 'افتتاحي مدين', 'افتتاحي دائن', 'حركة مدين', 'حركة دائن', 'ختامي مدين', 'ختامي دائن'];
            foreach ($data['accounts'] as $r) {
                $rows[] = [$r['code'], $r['name'], max(0, $r['opening']), max(0, -$r['opening']), $r['movement_debit'], $r['movement_credit'], max(0, $r['closing']), max(0, -$r['closing'])];
            }
            $rows[] = ['الإجمالي', '', ...array_values($data['trial'])];
        } elseif ($tab === 'statement') {
            $rows[] = ['الحساب', $account->code, $account->name];
            $rows[] = ['افتتاحي', $data['opening'], 'ختامي', $data['closing'], 'إشارة الرصيد', 'موجب مدين، سالب دائن'];
            $rows[] = ['التاريخ', 'رقم القيد', 'المرجع', 'البيان', 'مدين', 'دائن', 'الرصيد بعد القيد'];
            foreach ($data['statement'] as $r) {
                $rows[] = [$r['date'], $r['move'], $r['reference'] ?? '', $r['description'], $r['debit'], $r['credit'], $r['running']];
            }
        } else {
            $rows[] = ['الرمز', 'الحساب', 'الحالي', ...($data['comparison'] ? ['المقارنة'] : [])];
            foreach ($data[$tab] as $group) {
                $rows[] = ['', $group['label'], $group['amount'], ...($data['comparison'] ? [$group['comparison']] : [])];
                foreach ($group['rows'] as $r) {
                    $rows[] = [$r['code'], $r['name'], $r['amount'], ...($data['comparison'] ? [$r['comparison']] : [])];
                }
            }
            if ($tab === 'income') {
                $current = $data['income']['income']['amount'] - $data['income']['expenses']['amount'];
                $previous = $data['income']['income']['comparison'] - $data['income']['expenses']['comparison'];
                $rows[] = ['', 'صافي نتيجة الفترة', $current, ...($data['comparison'] ? [$previous] : [])];
            } else {
                $current = $data['position']['liabilities']['amount'] + $data['position']['equity']['amount'];
                $previous = $data['position']['liabilities']['comparison'] + $data['position']['equity']['comparison'];
                $rows[] = ['', 'الالتزامات وحقوق الملكية', $current, ...($data['comparison'] ? [$previous] : [])];
                $rows[] = ['', 'فرق التوازن', $data['position']['assets']['amount'] - $current, ...($data['comparison'] ? [$data['position']['assets']['comparison'] - $previous] : [])];
            }
        }

        return $rows;
    }
}
