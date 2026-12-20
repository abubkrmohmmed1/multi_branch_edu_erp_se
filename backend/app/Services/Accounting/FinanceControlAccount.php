<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reserved ledger codes, created only when first used with an approved posting policy. */
final class FinanceControlAccount
{
    public const PAYROLL_TAX = '2210';

    public const PAYROLL_INSURANCE = '2220';

    public const INVOICE_TAX = '2400';

    private const LABELS = [
        self::PAYROLL_TAX => 'Employee Income Tax Withheld',
        self::PAYROLL_INSURANCE => 'Employee Social Insurance Withheld',
        self::INVOICE_TAX => 'Invoice Tax Payable',
    ];

    public static function require(int $branch, string $code): int
    {
        $name = self::LABELS[$code];
        $existing = DB::table('account_accounts')->where(['branch_id' => $branch, 'code' => $code])->first();
        if ($existing) {
            if ($existing->account_type !== 'liability_payable' || $existing->name !== $name || ! $existing->reconcile) {
                throw ValidationException::withMessages(['account' => "الحساب {$code} مستخدم بتعريف مختلف. اعرض دليل الحسابات على الإدارة المالية قبل الترحيل."]);
            }

            return (int) $existing->id;
        }

        return (int) DB::table('account_accounts')->insertGetId(['branch_id' => $branch, 'code' => $code, 'name' => $name,
            'account_type' => 'liability_payable', 'reconcile' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function invoiceTaxCents(object $invoice): int
    {
        $saved = $invoice->invoice_tax_amount ?? null;
        if ($saved !== null) {
            $cents = PaymentAmount::cents($saved);
            if ($cents !== null && $cents === self::printedInvoiceTaxCents($invoice->print_lines ?? null)) {
                return $cents;
            }
        } elseif (self::printedInvoiceTaxCents($invoice->print_lines ?? null) === 0) {
            return 0;
        }

        throw ValidationException::withMessages(['invoice_tax_amount' => 'توجد ضريبة قديمة أو مبالغ غير متطابقة. يلزم مراجعة المستند والقيد قبل الإجراء.']);
    }

    public static function printedInvoiceTaxCents(?string $snapshot): ?int
    {
        if ($snapshot === null) {
            return 0;
        }
        $lines = json_decode($snapshot, true);
        if (! is_array($lines)) {
            return null;
        }
        $total = 0;
        foreach ($lines as $line) {
            if (is_array($line) && ($line['kind'] ?? null) === 'vat') {
                $amount = PaymentAmount::cents($line['amount'] ?? null);
                if ($amount === null || $total > 0) {
                    return null;
                }
                $total += $amount;
            }
        }

        return $total;
    }
}
