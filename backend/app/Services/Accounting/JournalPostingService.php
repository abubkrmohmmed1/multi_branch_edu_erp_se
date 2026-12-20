<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class JournalPostingService
{
    private const DEFAULT_ACCOUNTS = [
        ['code' => '1010', 'name' => 'Cash on Hand', 'account_type' => 'asset_cash', 'reconcile' => false],
        ['code' => '1020', 'name' => 'Bank Account', 'account_type' => 'asset_cash', 'reconcile' => false],
        ['code' => '1200', 'name' => 'Accounts Receivable', 'account_type' => 'asset_receivable', 'reconcile' => true],
        ['code' => '2100', 'name' => 'Accounts Payable', 'account_type' => 'liability_payable', 'reconcile' => true],
        ['code' => '2300', 'name' => 'Student Credit Liability', 'account_type' => 'liability_payable', 'reconcile' => true],
        ['code' => '2200', 'name' => 'Salaries & Wages Payable', 'account_type' => 'liability_payable', 'reconcile' => false],
        ['code' => '3100', 'name' => 'Retained Earnings', 'account_type' => 'equity', 'reconcile' => false],
        ['code' => '4000', 'name' => 'Tuition & Fee Income', 'account_type' => 'income', 'reconcile' => false],
        ['code' => '4010', 'name' => 'Other Operating Income', 'account_type' => 'income', 'reconcile' => false],
        ['code' => '5100', 'name' => 'Payroll & Operating Expense', 'account_type' => 'expense', 'reconcile' => false],
    ];

    private const DEFAULT_JOURNALS = [
        ['code' => 'CSH', 'name' => 'Cash Journal', 'type' => 'cash', 'default_account_code' => '1010'],
        ['code' => 'BNK', 'name' => 'Bank Journal', 'type' => 'bank', 'default_account_code' => '1020'],
        ['code' => 'INV', 'name' => 'Customer Invoices', 'type' => 'sale', 'default_account_code' => '4000'],
        ['code' => 'PAY', 'name' => 'Payroll Journal', 'type' => 'payroll', 'default_account_code' => '5100'],
        ['code' => 'GEN', 'name' => 'Miscellaneous Operations', 'type' => 'general', 'default_account_code' => '3100'],
    ];

    /**
     * Seed default chart of accounts and journals for a branch idempotently.
     *
     * @return array{accounts: array<string, int>, journals: array<string, int>}
     */
    public function ensureBranchSetup(int $branchId, string $currencyCode = 'SDG'): array
    {
        return DB::transaction(function () use ($branchId, $currencyCode) {
            $now = now();
            $accountsMap = [];

            foreach (self::DEFAULT_ACCOUNTS as $account) {
                $existing = DB::table('account_accounts')
                    ->where('branch_id', $branchId)
                    ->where('code', $account['code'])
                    ->first();

                if ($existing) {
                    $accountsMap[$account['code']] = (int) $existing->id;
                } else {
                    $accountsMap[$account['code']] = (int) DB::table('account_accounts')->insertGetId([
                        'branch_id' => $branchId,
                        'code' => $account['code'],
                        'name' => $account['name'],
                        'account_type' => $account['account_type'],
                        'reconcile' => $account['reconcile'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $journalsMap = [];

            foreach (self::DEFAULT_JOURNALS as $journal) {
                $existing = DB::table('account_journals')
                    ->where('branch_id', $branchId)
                    ->where('code', $journal['code'])
                    ->first();

                if ($existing) {
                    $journalsMap[$journal['code']] = (int) $existing->id;
                } else {
                    $journalsMap[$journal['code']] = (int) DB::table('account_journals')->insertGetId([
                        'branch_id' => $branchId,
                        'code' => $journal['code'],
                        'name' => $journal['name'],
                        'type' => $journal['type'],
                        'default_account_id' => $accountsMap[$journal['default_account_code']],
                        'currency_code' => $currencyCode,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            return [
                'accounts' => $accountsMap,
                'journals' => $journalsMap,
            ];
        });
    }

    /**
     * Post a balanced double-entry journal move inside a database transaction.
     *
     * @param  array<int, array{account_id?: int, account_code?: string, name?: string, debit?: float|int|string, credit?: float|int|string, partner_id?: int|null, amount_currency?: float|int|string, reconciled?: bool}>  $lines
     */
    public function postMove(
        int $branchId,
        string $journalCode,
        string $moveType,
        string $date,
        string $currency,
        array $lines,
        ?string $ref = null,
        ?string $partnerType = null,
        ?int $partnerId = null,
        ?int $reversedEntryId = null
    ): int {
        if (empty($lines)) {
            throw new InvalidArgumentException('Journal move must contain at least one line.');
        }

        return DB::transaction(function () use (
            $branchId,
            $journalCode,
            $moveType,
            $date,
            $currency,
            $lines,
            $ref,
            $partnerType,
            $partnerId,
            $reversedEntryId
        ) {
            DB::table('branches')->where('id', $branchId)->lockForUpdate()->first();
            app(PeriodLockService::class)->assertPostingOpen($branchId, $date);
            $setup = $this->ensureBranchSetup($branchId, $currency);

            $journalId = $setup['journals'][$journalCode]
                ?? DB::table('account_journals')
                    ->where('branch_id', $branchId)
                    ->where('code', $journalCode)
                    ->value('id');

            if (!$journalId) {
                throw new InvalidArgumentException("Journal [{$journalCode}] not found for branch [{$branchId}].");
            }

            $totalDebit = 0;
            $totalCredit = 0;
            $preparedLines = [];

            foreach ($lines as $line) {
                $debit = self::ledgerCents($line['debit'] ?? 0);
                $credit = self::ledgerCents($line['credit'] ?? 0);

                if ($debit < 0 || $credit < 0) {
                    throw new InvalidArgumentException('Debit and credit amounts must be non-negative.');
                }

                $accountId = $line['account_id'] ?? null;
                if (!$accountId && isset($line['account_code'])) {
                    $accountId = $setup['accounts'][$line['account_code']]
                        ?? DB::table('account_accounts')
                            ->where('branch_id', $branchId)
                            ->where('code', $line['account_code'])
                            ->value('id');
                }

                if (!$accountId) {
                    throw new InvalidArgumentException('Each move line must specify a valid account_id or account_code.');
                }

                if (($line['account_code'] ?? null) === '2300' && ! DB::table('account_accounts')->where([
                    'id' => $accountId, 'branch_id' => $branchId, 'account_type' => 'liability_payable', 'reconcile' => true,
                ])->exists()) {
                    throw ValidationException::withMessages(['account' => 'الحساب 2300 ليس معرفاً كالتزام قابل للتسوية. راجع دليل الحسابات.']);
                }

                $totalDebit += $debit;
                $totalCredit += $credit;

                $balance = self::ledgerDecimal($debit - $credit);
                $preparedLines[] = [
                    'branch_id' => $branchId,
                    'account_id' => (int) $accountId,
                    'partner_id' => $line['partner_id'] ?? $partnerId,
                    'name' => substr((string) ($line['name'] ?? $ref ?? $moveType), 0, 180),
                    'debit' => self::ledgerDecimal($debit),
                    'credit' => self::ledgerDecimal($credit),
                    'balance' => $balance,
                    'currency_code' => $currency,
                    'amount_currency' => self::ledgerDecimal(self::ledgerCents($line['amount_currency'] ?? $balance)),
                    'reconciled' => (bool) ($line['reconciled'] ?? false),
                ];
            }

            if ($totalDebit !== $totalCredit) {
                throw new InvalidArgumentException('Unbalanced journal move: debit '.self::ledgerDecimal($totalDebit)
                    .' differs from credit '.self::ledgerDecimal($totalCredit).'.');
            }

            $year = substr($date, 0, 4) ?: date('Y');
            $sequence = DB::table('account_moves')
                ->where('branch_id', $branchId)
                ->where('journal_id', $journalId)
                ->where('name', 'like', "{$journalCode}/{$year}/%")
                ->count() + 1;

            $moveName = sprintf('%s/%s/%04d', $journalCode, $year, $sequence);
            $now = now();

            $moveId = (int) DB::table('account_moves')->insertGetId([
                'branch_id' => $branchId,
                'journal_id' => (int) $journalId,
                'name' => $moveName,
                'move_type' => $moveType,
                'state' => 'posted',
                'date' => $date,
                'ref' => $ref ? substr($ref, 0, 120) : null,
                'currency_code' => $currency,
                'partner_type' => $partnerType,
                'partner_id' => $partnerId,
                'reversed_entry_id' => $reversedEntryId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($preparedLines as &$lineRow) {
                $lineRow['move_id'] = $moveId;
                $lineRow['created_at'] = $now;
                $lineRow['updated_at'] = $now;
            }
            unset($lineRow);

            DB::table('account_move_lines')->insert($preparedLines);

            return $moveId;
        });
    }

    private static function ledgerCents(float|int|string $value): int
    {
        // New flows send decimal strings. Existing payroll/invoice calculations are rounded once.
        $raw = is_float($value) ? number_format($value, 2, '.', '') : (string) $value;
        if (! preg_match('/\A(-?)([0-9]{1,12})(?:\.([0-9]{1,2}))?\z/', $raw, $parts)) {
            throw new InvalidArgumentException('Invalid ledger amount or scale.');
        }
        $amount = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$amount : $amount;
    }

    private static function ledgerDecimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '').sprintf('%d.%02d', intdiv(abs($cents), 100), abs($cents) % 100);
    }

    public function postInvoiceMove(
        int $branchId,
        float|string $amount,
        string $date,
        string $currency,
        ?string $ref = null,
        ?int $partnerId = null,
        string $partnerType = 'student',
        int $taxCents = 0
    ): int {
        $label = $ref ?: 'Customer Invoice';

        $net = self::ledgerCents($amount);
        if ($taxCents < 0 || $taxCents >= $net) {
            throw ValidationException::withMessages(['invoice_tax_amount' => 'مبلغ الضريبة أكبر من قيمة الفاتورة أو غير صالح.']);
        }
        $lines = [
            ['account_code' => '1200', 'name' => $label, 'debit' => $amount, 'credit' => 0],
            ['account_code' => '4000', 'name' => $label, 'debit' => 0, 'credit' => self::ledgerDecimal($net - $taxCents)],
        ];
        if ($taxCents > 0) {
            $lines[] = ['account_id' => FinanceControlAccount::require($branchId, FinanceControlAccount::INVOICE_TAX), 'name' => 'Invoice tax',
                'debit' => 0, 'credit' => self::ledgerDecimal($taxCents)];
        }

        return $this->postMove(
            $branchId,
            'INV',
            'out_invoice',
            $date,
            $currency,
            $lines,
            $ref,
            $partnerType,
            $partnerId
        );
    }

    public function postPaymentMove(
        int $branchId,
        float|string $amount,
        string $date,
        string $currency,
        string $journalCode = 'CSH',
        ?string $ref = null,
        ?int $partnerId = null,
        string $partnerType = 'student'
    ): int {
        $liquidityAccount = $journalCode === 'BNK' ? '1020' : '1010';
        $label = $ref ?: 'Customer Payment';

        return $this->postMove(
            $branchId,
            $journalCode,
            'entry',
            $date,
            $currency,
            [
                ['account_code' => $liquidityAccount, 'name' => $label, 'debit' => $amount, 'credit' => 0],
                ['account_code' => '1200', 'name' => $label, 'debit' => 0, 'credit' => $amount],
            ],
            $ref,
            $partnerType,
            $partnerId
        );
    }

    public function postPayrollMove(
        int $branchId,
        float $amount,
        string $date,
        string $currency,
        ?string $ref = null,
        ?int $partnerId = null,
        string $partnerType = 'employee'
    ): int {
        $label = $ref ?: 'Payroll Expense';

        return $this->postMove(
            $branchId,
            'PAY',
            'entry',
            $date,
            $currency,
            [
                ['account_code' => '5100', 'name' => $label, 'debit' => $amount, 'credit' => 0],
                ['account_code' => '2200', 'name' => $label, 'debit' => 0, 'credit' => $amount],
            ],
            $ref,
            $partnerType,
            $partnerId
        );
    }
}
