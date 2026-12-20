<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only reports over one branch and one posted journal currency at a time. */
final class FinancialLedgerReport
{
    public const TYPES = [
        'asset_cash' => 'assets', 'asset_receivable' => 'assets', 'liability_payable' => 'liabilities',
        'equity' => 'equity', 'income' => 'income', 'expense' => 'expenses',
    ];

    private const EXPECTED_GROUPS = ['1010' => 'assets', '1020' => 'assets', '1200' => 'assets', '2100' => 'liabilities',
        '2200' => 'liabilities', '2210' => 'liabilities', '2220' => 'liabilities', '2300' => 'liabilities', '2400' => 'liabilities', '3100' => 'equity', '4000' => 'income', '4010' => 'income', '5100' => 'expenses', '5200' => 'expenses'];

    // Translate only the built-in labels; branch-specific chart names remain as recorded.
    private const BUILTIN_LABELS = [
        '1010' => ['Cash on Hand', 'النقدية بالصندوق'], '1020' => ['Bank Account', 'الحساب البنكي'],
        '1200' => ['Accounts Receivable', 'الذمم المدينة'], '2100' => ['Accounts Payable', 'ذمم الموردين الدائنة'],
        '2200' => ['Salaries & Wages Payable', 'الرواتب والأجور المستحقة'],
        '2210' => ['Employee Income Tax Withheld', 'ضريبة أجور مستقطعة'], '2220' => ['Employee Social Insurance Withheld', 'تأمينات اجتماعية مستقطعة'],
        '2400' => ['Invoice Tax Payable', 'ضريبة الفواتير المستحقة'], '2300' => ['Student Credit Liability', 'أرصدة الطلاب الدائنة'],
        '3100' => ['Retained Earnings', 'الأرباح المرحلة'], '4000' => ['Tuition & Fee Income', 'إيرادات الرسوم الدراسية'],
        '4010' => ['Other Operating Income', 'إيرادات التشغيل الأخرى'], '5100' => ['Payroll & Operating Expense', 'الرواتب ومصروفات التشغيل'],
        '5200' => ['General Operating Expense', 'مصروفات التشغيل العامة'],
    ];

    public static function accountLabel(string $code, string $name): string
    {
        $label = self::BUILTIN_LABELS[$code] ?? null;

        return $label && $label[0] === $name ? $label[1] : $name;
    }

    public const PAGE_SIZE = 35;

    public const EXPORT_LIMIT = 5000;

    public static function ready(): bool
    {
        return Schema::hasTable('account_moves') && Schema::hasTable('account_accounts') && Schema::hasTable('account_move_lines')
            && Schema::hasColumn('payments', 'move_id');
    }

    public static function currencies(int $branch, string $fallback): array
    {
        return DB::table('account_moves')->where(['branch_id' => $branch, 'state' => 'posted'])->distinct()->pluck('currency_code')
            ->push($fallback)->filter(fn ($code) => is_string($code) && preg_match('/\A[A-Z]{3}\z/', $code))
            ->unique()->sort()->values()->all();
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').PaymentAmount::decimal(abs($cents));
    }

    private static function signedCents(mixed $amount): ?int
    {
        // SQLite yields a float for DECIMAL values; check excess scale before rounding to an exact integer.
        if (is_float($amount)) {
            if (! is_finite($amount) || abs($amount - round($amount, 2)) > 0.000001) {
                return null;
            }
            $amount = number_format($amount, 2, '.', '');
        }
        if (! preg_match('/\A(-?)([0-9]{1,12})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts)) {
            return null;
        }
        $cents = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$cents : $cents;
    }

    public function build(int $branch, string $currency, array $filters, ?int $accountId, bool $export = false): array
    {
        return DB::transaction(function () use ($branch, $currency, $filters, $accountId, $export) {
            $from = $filters['from'];
            $to = $filters['to'];
            $compFrom = $filters['compare_from'] ?? null;
            $compTo = $filters['compare_to'] ?? null;
            $rows = [];
            $statement = [];
            $statementTotal = 0;
            $running = 0;
            $integrity = ['invalid_moves' => 0, 'orphan_lines' => 0, 'invalid_currency' => 0, 'invalid_date' => 0];
            $sampleMoves = [];
            $seenPosted = 0;
            $unknown = [];
            $incomeNeedsReview = 0;
            $comparisonPosted = 0;
            $current = null;
            $start = $export ? 0 : ((int) ($filters['line_page'] ?? 1) - 1) * self::PAGE_SIZE;
            $end = $start + ($export ? self::EXPORT_LIMIT : self::PAGE_SIZE);
            $finishMove = function (?array $move) use (&$integrity, &$sampleMoves, &$incomeNeedsReview): void {
                if ($move && ($move['bad'] || $move['line_count'] < 2 || $move['delta'] !== 0)) {
                    $integrity['invalid_moves']++;
                    if (count($sampleMoves) < 5) {
                        $sampleMoves[] = $move['name'];
                    }
                } elseif ($move && $move['income_period'] && $move['nominal'] && $move['equity']) {
                    // The ledger has no trusted closing-entry classification. Do not guess which rows to exclude from income.
                    $incomeNeedsReview++;
                }
            };
            $stream = DB::table('account_moves as m')->where(['m.branch_id' => $branch, 'm.currency_code' => $currency, 'm.state' => 'posted'])
                ->where('m.date', '<=', $to)->leftJoin('account_move_lines as l', 'l.move_id', '=', 'm.id')
                ->leftJoin('account_accounts as a', 'a.id', '=', 'l.account_id')->leftJoin('account_journals as j', 'j.id', '=', 'm.journal_id')
                ->orderBy('m.date')->orderBy('m.id')->orderBy('l.id')->select([
                    'm.id as move_id', 'm.date', 'm.name as move_name', 'm.ref', 'm.reversed_entry_id',
                    'l.id as line_id', 'l.branch_id as line_branch', 'l.currency_code as line_currency', 'l.debit', 'l.credit', 'l.balance',
                    'l.name as description', 'a.id as account_id', 'a.branch_id as account_branch', 'a.code', 'a.name as account_name', 'a.account_type',
                    'j.branch_id as journal_branch', 'j.code as journal_code',
                ])->cursor();
            foreach ($stream as $row) {
                if ($current === null || $current['id'] !== (int) $row->move_id) {
                    $finishMove($current);
                    $seenPosted++;
                    $comparisonPosted += (int) ($compTo !== null && $row->date <= $compTo);
                    $current = ['id' => (int) $row->move_id, 'name' => $row->move_name, 'delta' => 0, 'line_count' => 0,
                        'income_period' => $row->date >= $from || ($compTo !== null && $row->date >= $compFrom && $row->date <= $compTo),
                        'nominal' => false, 'equity' => false, 'bad' => (int) $row->journal_branch !== $branch || ! self::isDate($row->date)];
                }
                $debit = self::signedCents($row->debit);
                $credit = self::signedCents($row->credit);
                if ($row->line_id === null || ! $row->account_id || (int) $row->account_branch !== $branch || (int) $row->line_branch !== $branch
                    || $row->line_currency !== $currency || $debit === null || $credit === null || $debit < 0 || $credit < 0
                    || ($debit > 0 && $credit > 0) || self::signedCents($row->balance) !== ($debit - $credit)) {
                    $current['bad'] = true;

                    continue;
                }
                $current['line_count']++;
                $delta = $debit - $credit;
                $current['delta'] += $delta;
                $id = (int) $row->account_id;
                $type = self::TYPES[$row->account_type] ?? null;
                if ($type === null || (self::EXPECTED_GROUPS[$row->code] ?? $type) !== $type) {
                    $unknown[$id] = $row->code;
                }
                $current['nominal'] = $current['nominal'] || ($delta !== 0 && in_array($type, ['income', 'expenses'], true));
                $current['equity'] = $current['equity'] || ($delta !== 0 && $type === 'equity');
                $rows[$id] ??= ['id' => $id, 'code' => $row->code, 'name' => self::accountLabel($row->code, $row->account_name), 'type' => $type,
                    'opening' => 0, 'movement_debit' => 0, 'movement_credit' => 0, 'closing' => 0, 'compare_income' => 0, 'compare_closing' => 0];
                $rows[$id]['closing'] += $delta;
                if ($row->date < $from) {
                    $rows[$id]['opening'] += $delta;
                } else {
                    $rows[$id]['movement_debit'] += $debit;
                    $rows[$id]['movement_credit'] += $credit;
                }
                if ($compTo !== null && $row->date <= $compTo) {
                    $rows[$id]['compare_closing'] += $delta;
                    if ($row->date >= $compFrom) {
                        $rows[$id]['compare_income'] += $delta;
                    }
                }
                if ($accountId === $id) {
                    $running += $delta;
                    if ($row->date >= $from) {
                        if ($statementTotal >= $start && $statementTotal < $end) {
                            $statement[] = ['date' => $row->date, 'move_id' => (int) $row->move_id, 'move' => $row->move_name,
                                'reference' => $row->ref, 'reverses' => $row->reversed_entry_id, 'journal' => $row->journal_code,
                                'description' => $row->description, 'debit' => $debit, 'credit' => $credit, 'running' => $running];
                        }
                        $statementTotal++;
                    }
                }
            }
            $finishMove($current);
            $integrity['orphan_lines'] = DB::table('account_move_lines as l')->where(['l.branch_id' => $branch, 'l.currency_code' => $currency])
                ->leftJoin('account_moves as m', 'm.id', '=', 'l.move_id')->whereNull('m.id')->count();
            $integrity['invalid_currency'] = DB::table('account_moves')->where(['branch_id' => $branch, 'state' => 'posted'])
                ->where('date', '<=', $to)->distinct()->pluck('currency_code')->reject(fn ($code) => is_string($code) && preg_match('/\A[A-Z]{3}\z/', $code))->count();
            $integrity['invalid_date'] = DB::table('account_moves')->where(['branch_id' => $branch, 'currency_code' => $currency, 'state' => 'posted'])
                ->distinct()->pluck('date')->reject(fn ($date) => is_string($date) && self::isDate($date))->count();
            uasort($rows, fn ($a, $b) => strnatcasecmp($a['code'], $b['code']));
            $coverage = $this->coverage($branch, $currency, $to, $compTo);
            $valid = array_sum($integrity) === 0;

            return ['accounts' => $rows, 'trial' => $this->trial($rows), 'income' => $this->income($rows), 'position' => $this->position($rows),
                'statement' => $statement, 'statement_count' => $statementTotal, 'opening' => $rows[$accountId]['opening'] ?? 0,
                'closing' => $rows[$accountId]['closing'] ?? 0, 'coverage' => $coverage, 'valid' => $valid, 'integrity' => $integrity,
                'seen_posted' => $seenPosted, 'sample_moves' => $sampleMoves, 'unknown' => array_values($unknown),
                'statements_available' => $valid && $seenPosted > 0 && $unknown === [] && array_sum($coverage) === 0, 'income_needs_review' => $incomeNeedsReview,
                'comparison' => $compTo !== null, 'comparison_posted' => $comparisonPosted];
        });
    }

    private static function isDate(string $date): bool
    {
        $p = explode('-', $date);

        return preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1 && checkdate((int) $p[1], (int) $p[2], (int) $p[0]);
    }

    private function coverage(int $branch, string $currency, string $to, ?string $comparisonTo): array
    {
        $legacy = Schema::hasTable('fiscal_closings') ? DB::table('fiscal_closings')->where('branch_id', $branch)
            ->whereDate('closed_at', '<=', $to)->where(fn ($q) => $q->where('total_carried_balance', '!=', 0)->orWhere('students_carried_count', '>', 0))->count() : 0;
        // Draft creation is not issuance. A valid issue move after the cutoff means the invoice was not yet issued.
        $invoiceScope = DB::table('invoices as i')->where(['i.branch_id' => $branch, 'i.currency_code' => $currency])
            ->where(fn ($q) => $q->whereNull('i.state')->orWhere('i.state', '!=', 'draft'));
        $invoices = (clone $invoiceScope)->whereDate('i.created_at', '<=', $to)->where('i.net_amount', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_moves as entry')->whereColumn('entry.id', 'i.move_id')
                ->whereColumn('entry.branch_id', 'i.branch_id')->whereColumn('entry.currency_code', 'i.currency_code')
                ->whereColumn('entry.ref', 'i.invoice_number')->where('entry.state', 'posted')->where('entry.move_type', 'out_invoice'))->count();
        $taxLegacy = (clone $invoiceScope)->join('account_moves as tax_entry', 'tax_entry.id', '=', 'i.move_id')
            ->where('tax_entry.date', '<=', $to)->whereColumn('tax_entry.branch_id', 'i.branch_id')->whereColumn('tax_entry.currency_code', 'i.currency_code')
            ->where('tax_entry.state', 'posted')->whereNull('i.invoice_tax_amount')->where('i.print_lines', 'like', '%"vat"%')
            ->pluck('i.print_lines')->filter(fn ($lines) => (FinanceControlAccount::printedInvoiceTaxCents($lines) ?? 1) > 0)->count();
        $bankDates = BankPaymentService::accountingDateReview($branch)->where('m.currency_code', $currency)
            ->where(function ($q) use ($to, $comparisonTo) {
                foreach (array_filter([$to, $comparisonTo]) as $cutoff) {
                    $q->orWhere(fn ($q) => $q->where('statement.transaction_date', '<=', $cutoff)->where('m.date', '>', $cutoff))
                        ->orWhere(fn ($q) => $q->where('m.date', '<=', $cutoff)->where('statement.transaction_date', '>', $cutoff));
                }
            })->count();
        $payments = DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->where(['p.branch_id' => $branch, 'i.currency_code' => $currency])->whereDate('p.paid_at', '<=', $to)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_moves as entry')->whereColumn('entry.id', 'p.move_id')
                ->whereColumn('entry.branch_id', 'p.branch_id')->whereColumn('entry.currency_code', 'i.currency_code')->where('entry.state', 'posted')->where('entry.date', '<=', $to))->count();
        $revenue = Schema::hasTable('other_revenue_receipts') ? $this->unlinked('other_revenue_receipts', $branch, $currency, $to, 'received_on', ['posted']) : 0;
        $expenses = Schema::hasTable(OperatingExpenseService::DOCS) ? $this->unlinked(OperatingExpenseService::DOCS, $branch, $currency, $to, 'posting_on', ['posted', 'reversed']) : 0;
        $settlements = $this->unlinked(OperatingExpenseService::PAY, $branch, $currency, $to, 'confirmed_on', ['confirmed']);
        $settlements += DB::table(OperatingExpenseService::PAY)->where(['branch_id' => $branch, 'currency_code' => $currency, 'state' => 'confirmed'])
            ->where('recorded_on', '<=', $to)->whereNull('confirmed_on')->count();

        $payroll = $this->payrollCoverage($branch, $currency, $to);

        $invoiceAdjustments = DB::table('invoice_credit_notes as src')->where(['src.branch_id' => $branch, 'src.currency_code' => $currency])
            ->whereDate('src.created_at', '<=', $to)->whereNotExists(fn ($q) => $this->linked($q, 'src.move_id', $branch, $currency, $to))->count();
        $invoiceAdjustments += DB::table('annual_invoice_items as src')->join('invoices as i', 'i.id', '=', 'src.invoice_id')
            ->where(['src.branch_id' => $branch, 'i.branch_id' => $branch, 'i.currency_code' => $currency, 'src.kind' => 'addition'])
            ->whereDate('src.created_at', '<=', $to)->whereNotExists(fn ($q) => $this->linked($q, 'src.move_id', $branch, $currency, $to))->count();
        $revenue += DB::table('other_revenue_corrections as src')->join('other_revenue_receipts as r', 'r.id', '=', 'src.receipt_id')
            ->where(['r.branch_id' => $branch, 'r.currency_code' => $currency, 'src.kind' => OtherRevenueCorrectionService::CASH_ERROR])
            ->where('src.effective_on', '<=', $to)->whereNotExists(fn ($q) => $this->linked($q, 'src.move_id', $branch, $currency, $to))->count();
        $expenses += DB::table(OperatingExpenseService::DOCS.' as src')->where(['src.branch_id' => $branch, 'src.currency_code' => $currency, 'src.state' => 'reversed'])
            ->where('src.reversed_on', '<=', $to)->whereNotExists(fn ($q) => $this->linked($q, 'src.reversal_move_id', $branch, $currency, $to))->count();
        $expenses += DB::table(OperatingExpenseService::DOCS)->where(['branch_id' => $branch, 'currency_code' => $currency, 'state' => 'reversed'])
            ->where('posting_on', '<=', $to)->whereNull('reversed_on')->count();

        return compact('legacy', 'invoices', 'payments', 'invoiceAdjustments', 'payroll', 'revenue', 'expenses', 'settlements', 'taxLegacy', 'bankDates');
    }

    private function payrollCoverage(int $branch, string $currency, string $to): int
    {
        $runs = DB::table('payroll_runs')->where(['branch_id' => $branch, 'currency_code' => $currency])->whereIn('status', ['approved', 'paid'])
            ->where('total_gross', '>', 0)->where(fn ($q) => $q->where('accounting_on', '<=', $to)
                ->orWhere(fn ($q) => $q->whereNull('accounting_on')->where('payroll_month', '<=', substr($to, 0, 7))))->get();
        if ($runs->isEmpty()) {
            return 0;
        }
        $moves = DB::table('account_moves')->where(['branch_id' => $branch, 'currency_code' => $currency, 'state' => 'posted'])
            ->where('date', '<=', $to)->whereIn('ref', $runs->map(fn ($run) => 'PAY-'.$run->payroll_month.'-'.$run->id))->get(['id', 'ref', 'date'])->groupBy('ref');
        $lines = DB::table('account_move_lines as l')->join('account_accounts as a', 'a.id', '=', 'l.account_id')->where('a.branch_id', $branch)
            ->where(['l.branch_id' => $branch, 'l.currency_code' => $currency])->whereIn('l.move_id', $moves->flatten(1)->pluck('id'))
            ->get(['l.move_id', 'a.code', 'l.debit', 'l.credit'])->groupBy('move_id');
        $items = DB::table('payroll_items')->whereIn('payroll_run_id', $runs->pluck('id'))->get(['payroll_run_id', 'tax_deduction', 'social_insurance_deduction', 'absence_deduction'])
            ->groupBy('payroll_run_id');
        return $runs->filter(function ($run) use ($moves, $lines, $items, $to) {
            if ($run->accounting_on === null && $run->payroll_month === substr($to, 0, 7) && substr($run->created_at ?? '', 0, 10) > $to) {
                return false;
            }
            $linked = $moves->get('PAY-'.$run->payroll_month.'-'.$run->id, collect());
            $posted = $linked->first();
            $detail = $items->get($run->id, collect());
            $asOf = $run->accounting_on;
            if ($linked->count() !== 1 || ($asOf !== null && $posted->date !== $asOf)
                || ($asOf === null && (substr($posted->date, 0, 7) !== $run->payroll_month || (self::signedCents($run->total_deductions) ?? 0) > 0))) {
                return true;
            }
            $gross = self::signedCents($run->total_gross) ?? 0;
            $earn = self::signedCents($run->total_net) ?? 0;
            $tax = $detail->sum(fn ($item) => self::signedCents($item->tax_deduction) ?? 0);
            $insurance = $detail->sum(fn ($item) => self::signedCents($item->social_insurance_deduction) ?? 0);
            $absence = $detail->sum(fn ($item) => self::signedCents($item->absence_deduction) ?? 0);
            $expected = array_filter([5100 => $gross - $absence, 2200 => -$earn, 2210 => -$tax, 2220 => -$insurance]);
            $actual = $lines->get($posted->id, collect())->groupBy('code')->map(fn ($rows) => $rows->sum(fn ($l) => (self::signedCents($l->debit) ?? 0) - (self::signedCents($l->credit) ?? 0)))->all();
            ksort($actual);
            ksort($expected);

            return $actual !== $expected || ($asOf !== null && $detail->isEmpty()) || $gross - $earn !== $tax + $insurance + $absence;
        })->count();
    }

    private function unlinked(string $table, int $branch, string $currency, string $to, string $date, array $states): int
    {
        return DB::table($table.' as source')->where(['source.branch_id' => $branch, 'source.currency_code' => $currency])
            ->whereIn('source.state', $states)->where('source.'.$date, '<=', $to)
            ->whereNotExists(fn ($q) => $this->linked($q, 'source.move_id', $branch, $currency, $to))->count();
    }

    private function linked($q, string $field, int $branch, string $currency, string $to)
    {
        return $q->selectRaw('1')->from('account_moves as entry')->whereColumn('entry.id', $field)
            ->where(['entry.branch_id' => $branch, 'entry.currency_code' => $currency, 'entry.state' => 'posted'])->where('entry.date', '<=', $to);
    }

    private function trial(array $rows): array
    {
        $totals = array_fill_keys(['open_debit', 'open_credit', 'movement_debit', 'movement_credit', 'close_debit', 'close_credit'], 0);
        foreach ($rows as $r) {
            $totals['open_debit'] += max(0, $r['opening']);
            $totals['open_credit'] += max(0, -$r['opening']);
            $totals['movement_debit'] += $r['movement_debit'];
            $totals['movement_credit'] += $r['movement_credit'];
            $totals['close_debit'] += max(0, $r['closing']);
            $totals['close_credit'] += max(0, -$r['closing']);
        }

        return $totals;
    }

    private function income(array $rows): array
    {
        $groups = ['income' => [], 'expenses' => []];
        foreach ($rows as $r) {
            if (isset($groups[$r['type']])) {
                $sign = $r['type'] === 'income' ? -1 : 1;
                $groups[$r['type']][] = $r + ['amount' => $sign * ($r['movement_debit'] - $r['movement_credit']), 'comparison' => $sign * $r['compare_income']];
            }
        }

        return $this->totals($groups, ['income' => 'الإيرادات', 'expenses' => 'المصروفات']);
    }

    private function position(array $rows): array
    {
        $groups = ['assets' => [], 'liabilities' => [], 'equity' => []];
        $carry = $prior = 0;
        foreach ($rows as $r) {
            if (isset($groups[$r['type']])) {
                $sign = $r['type'] === 'assets' ? 1 : -1;
                $groups[$r['type']][] = $r + ['amount' => $sign * $r['closing'], 'comparison' => $sign * $r['compare_closing']];
            } elseif (in_array($r['type'], ['income', 'expenses'], true)) {
                // Any valid historic close already offsets those nominal accounts. Keep only the unreclassified remainder.
                $carry -= $r['closing'];
                $prior -= $r['compare_closing'];
            }
        }
        $groups['equity'][] = ['id' => null, 'code' => '', 'name' => 'صافي النتيجة المتراكم غير المقفل', 'amount' => $carry, 'comparison' => $prior];

        return $this->totals($groups, ['assets' => 'الأصول', 'liabilities' => 'الالتزامات', 'equity' => 'حقوق الملكية']);
    }

    private function totals(array $groups, array $labels): array
    {
        $out = [];
        foreach ($groups as $key => $rows) {
            $out[$key] = ['label' => $labels[$key], 'rows' => $rows, 'amount' => array_sum(array_column($rows, 'amount')),
                'comparison' => array_sum(array_column($rows, 'comparison'))];
        }

        return $out;
    }
}
