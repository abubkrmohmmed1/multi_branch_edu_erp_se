<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Applies receivables and student liability entries without issuing a cash refund. */
final class StudentCreditService
{
    public function __construct(private JournalPostingService $ledger) {}

    public function issueAdditionalFee(int $branch, int $studentId, array $input, int $approver): array
    {
        return $this->inBranch($branch, function () use ($branch, $studentId, $input, $approver) {
            $amount = PaymentAmount::cents($input['amount']);
            $existing = DB::table('invoices')->where('branch_id', $branch)->where('billing_request_key', $input['request_key'])->first();
            if ($existing) {
                if ((int) $existing->student_id !== $studentId || $existing->academic_year !== $input['academic_year']
                    || $existing->currency_code !== $input['currency_code'] || PaymentAmount::cents($existing->gross_amount) !== $amount
                    || $existing->billing_reason !== $input['reason']) {
                    $this->reject('request_key', 'مفتاح الطلب مستخدم لمحتوى آخر.');
                }

                return ['data' => $existing, 'created' => false];
            }
            $this->reject('invoice_id', 'تُضاف الرسوم إلى الفاتورة السنوية الحالية، ولا تُصدر لها فاتورة مستقلة جديدة.');
        });
    }

    public function issueNote(int $branch, int $invoiceId, array $input, int $approver): array
    {
        return $this->inBranch($branch, function () use ($branch, $invoiceId, $input, $approver) {
            $amount = PaymentAmount::cents($input['amount']);
            $taxInput = isset($input['invoice_tax_amount']) ? PaymentAmount::cents($input['invoice_tax_amount']) : null;
            $duplicate = DB::table('invoice_credit_notes')->where('branch_id', $branch)->where('request_key', $input['request_key'])->first();
            if ($duplicate) {
                if ((int) $duplicate->invoice_id !== $invoiceId || $amount !== PaymentAmount::cents($duplicate->amount)
                    || ($taxInput ?? 0) !== (PaymentAmount::cents($duplicate->invoice_tax_amount ?? null) ?? 0)
                    || $duplicate->reason !== $input['reason']) {
                    $this->reject('request_key', 'مفتاح الطلب مستخدم لمحتوى آخر.');
                }

                return ['data' => $duplicate, 'created' => false];
            }
            $invoice = $this->invoice($branch, $invoiceId);
            $net = PaymentAmount::cents($invoice?->net_amount);
            $paid = PaymentAmount::cents($invoice?->paid_amount);
            if (! $invoice || $invoice->state !== 'posted' || $net === null || $paid === null
                || $paid > $net || $amount === null || $amount <= 0 || $amount > $net) {
                $this->reject('amount', 'لا يمكن إصدار إشعار بهذا المبلغ لهذه الفاتورة.');
            }
            if (! $this->hasOriginalInvoiceMove($invoice)) {
                $this->reject('invoice_id', 'الفاتورة لا ترتبط بقيد إصدار مؤكد. ارفعها للمراجعة ولا تنشئ قيداً دون الأصل.');
            }

            $open = $net - $paid;
            $reduceReceivable = min($open, $amount);
            $addCredit = $amount - $reduceReceivable;
            $number = 'CN-'.now()->format('ym').'-'.strtoupper(Str::random(12));
            $originalTax = FinanceControlAccount::invoiceTaxCents($invoice);
            if ($originalTax > 0) {
                $taxAccount = FinanceControlAccount::require($branch, FinanceControlAccount::INVOICE_TAX);
                $recorded = DB::table('account_move_lines')->where(['move_id' => $invoice->move_id, 'branch_id' => $branch,
                    'currency_code' => $invoice->currency_code, 'account_id' => $taxAccount, 'debit' => 0])->get(['credit']);
                if ($recorded->count() !== 1 || PaymentAmount::cents($recorded->first()->credit) !== $originalTax) {
                    $this->reject('invoice_tax_amount', 'مبلغ ضريبة الإصدار لا يطابق قيد الالتزام. راجع القيد قبل إصدار إشعار دائن.');
                }
            }
            $taxRemaining = $originalTax - DB::table('invoice_credit_notes')->where(['branch_id' => $branch, 'invoice_id' => $invoiceId])
                ->pluck('invoice_tax_amount')->sum(fn ($value) => PaymentAmount::cents($value) ?? 0);
            if ($taxRemaining < 0 || ($originalTax > 0 && $taxInput === null) || ($taxInput ?? 0) > min($amount, $taxRemaining)
                || $amount - ($taxInput ?? 0) > $net - $taxRemaining) {
                $this->reject('invoice_tax_amount', 'حدد جزء الضريبة من الإشعار بما يطابق الفاتورة والرصيد المتبقي. أدخل صفراً صراحة إذا كان التصحيح دون ضريبة.');
            }
            $tax = $taxInput ?? 0;
            $lines = [];
            if ($amount > $tax) {
                $lines[] = ['account_code' => '4000', 'debit' => PaymentAmount::decimal($amount - $tax), 'credit' => 0];
            }
            if ($tax > 0) {
                $lines[] = ['account_id' => FinanceControlAccount::require($branch, FinanceControlAccount::INVOICE_TAX),
                    'debit' => PaymentAmount::decimal($tax), 'credit' => 0];
            }
            if ($reduceReceivable > 0) {
                $lines[] = ['account_code' => '1200', 'debit' => 0, 'credit' => PaymentAmount::decimal($reduceReceivable)];
            }
            if ($addCredit > 0) {
                $lines[] = ['account_code' => '2300', 'debit' => 0, 'credit' => PaymentAmount::decimal($addCredit)];
            }
            $move = $this->ledger->postMove(
                $branch, 'INV', 'out_refund', now()->toDateString(), $invoice->currency_code,
                $lines, $number, 'student', (int) $invoice->student_id, (int) $invoice->move_id,
            );
            $id = DB::table('invoice_credit_notes')->insertGetId([
                'branch_id' => $branch, 'invoice_id' => $invoiceId, 'move_id' => $move, 'original_move_id' => $invoice->move_id,
                'credit_number' => $number, 'currency_code' => $invoice->currency_code, 'request_key' => $input['request_key'],
                'amount' => PaymentAmount::decimal($amount), 'invoice_tax_amount' => PaymentAmount::decimal($tax), 'receivable_credit_amount' => PaymentAmount::decimal($reduceReceivable),
                'student_credit_amount' => PaymentAmount::decimal($addCredit), 'approved_by' => $approver,
                'reason' => $input['reason'], 'created_at' => now(),
            ]);
            if ($addCredit > 0) {
                $this->createEntry($invoice, 'invoice_credit_note', $id, $move, $addCredit);
            }
            $newNet = $net - $amount;
            $newPaid = $paid - $addCredit;
            $newStatus = $newPaid === $newNet ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
            DB::table('invoices')->where('id', $invoiceId)->update([
                'net_amount' => PaymentAmount::decimal($newNet), 'paid_amount' => PaymentAmount::decimal($newPaid),
                'status' => $newStatus, 'state' => $newNet === 0 ? 'cancel' : 'posted', 'updated_at' => now(),
            ]);
            $this->audit($branch, $approver, 'invoice_credit_note_issued', 'invoice_credit_note', $id, [
                'invoice_id' => $invoiceId, 'move_id' => $move, 'reason' => $input['reason'], 'currency_code' => $invoice->currency_code,
            ]);

            return ['data' => DB::table('invoice_credit_notes')->find($id), 'created' => true];
        });
    }

    public function allocate(int $branch, int $creditId, array $input, int $approver): array
    {
        return $this->inBranch($branch, function () use ($branch, $creditId, $input, $approver) {
            $invoiceId = (int) $input['invoice_id'];
            $amount = PaymentAmount::cents($input['amount']);
            $duplicate = DB::table('student_credit_allocations')->where('branch_id', $branch)->where('request_key', $input['request_key'])->first();
            if ($duplicate) {
                if ((int) $duplicate->credit_entry_id !== $creditId || (int) $duplicate->invoice_id !== $invoiceId
                    || $amount !== PaymentAmount::cents($duplicate->amount) || $duplicate->reason !== $input['reason']) {
                    $this->reject('request_key', 'مفتاح الطلب مستخدم لمحتوى آخر.');
                }

                return ['data' => $duplicate, 'created' => false];
            }
            $credit = DB::table('student_credit_entries')->where('branch_id', $branch)->where('id', $creditId)->lockForUpdate()->first();
            $invoice = $this->invoice($branch, $invoiceId);
            if (! $credit || ! $invoice || (int) $invoice->student_id !== (int) $credit->student_id
                || $invoice->currency_code !== $credit->currency_code || ! BankPaymentService::isOpen($invoice)
                || ! $this->hasOriginalInvoiceMove($invoice)) {
                $this->reject('invoice_id', 'يلزم أصل قيد وفاتورة مفتوحة للطالب نفسه في الفرع والعملة نفسيهما.');
            }
            $origin = $this->invoice($branch, (int) $credit->source_invoice_id);
            $originYear = $origin ? $this->academicYear($origin->academic_year) : null;
            $targetYear = $this->academicYear($invoice->academic_year);
            if ($originYear === null || $targetYear === null || $targetYear < $originYear
                || ($targetYear === $originYear && $invoice->billing_kind !== 'additional_fee')) {
                $this->reject('invoice_id', 'تحتاج فاتورة لسنة لاحقة، أو فاتورة رسوم إضافية مثبتة في السنة نفسها.');
            }
            $available = PaymentAmount::cents($credit->available_amount);
            $paid = PaymentAmount::cents($invoice->paid_amount);
            $net = PaymentAmount::cents($invoice->net_amount);
            if ($amount === null || $amount <= 0 || $amount > $available || $amount > $net - $paid) {
                $this->reject('amount', 'لا يمكن تخصيص أكثر من الرصيد الدائن أو المتبقي على الفاتورة.');
            }
            $ref = 'ALLOC-'.strtoupper(Str::random(18));
            $decimal = PaymentAmount::decimal($amount);
            $move = $this->ledger->postMove($branch, 'GEN', 'entry', now()->toDateString(), $credit->currency_code, [
                ['account_code' => '2300', 'debit' => $decimal, 'credit' => 0],
                ['account_code' => '1200', 'debit' => 0, 'credit' => $decimal],
            ], $ref, 'student', (int) $invoice->student_id);
            $id = DB::table('student_credit_allocations')->insertGetId([
                'branch_id' => $branch, 'credit_entry_id' => $creditId, 'invoice_id' => $invoiceId, 'move_id' => $move,
                'request_key' => $input['request_key'], 'amount' => $decimal, 'approved_by' => $approver,
                'reason' => $input['reason'], 'created_at' => now(),
            ]);
            DB::table('student_credit_entries')->where('id', $creditId)->update([
                'available_amount' => PaymentAmount::decimal($available - $amount), 'updated_at' => now(),
            ]);
            DB::table('invoices')->where('id', $invoiceId)->update([
                'paid_amount' => PaymentAmount::decimal($paid + $amount), 'status' => $paid + $amount === $net ? 'paid' : 'partial',
                'updated_at' => now(),
            ]);
            $this->audit($branch, $approver, 'student_credit_allocated', 'student_credit_allocation', $id, [
                'credit_entry_id' => $creditId, 'invoice_id' => $invoiceId, 'move_id' => $move, 'reason' => $input['reason'],
            ]);

            return ['data' => DB::table('student_credit_allocations')->find($id), 'created' => true];
        });
    }

    public function createEntry(object $invoice, string $source, int $sourceId, int $move, int $cents): void
    {
        DB::table('student_credit_entries')->insert([
            'branch_id' => $invoice->branch_id, 'student_id' => $invoice->student_id, 'currency_code' => $invoice->currency_code,
            'source_type' => $source, 'source_id' => $sourceId, 'source_invoice_id' => $invoice->id, 'move_id' => $move,
            'amount' => PaymentAmount::decimal($cents), 'available_amount' => PaymentAmount::decimal($cents),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function hasOriginalInvoiceMove(object $invoice): bool
    {
        if (! $invoice->move_id || ! DB::table('account_moves')->where([
            'id' => $invoice->move_id, 'branch_id' => $invoice->branch_id, 'state' => 'posted', 'move_type' => 'out_invoice',
            'ref' => $invoice->invoice_number, 'currency_code' => $invoice->currency_code,
            'partner_type' => 'student', 'partner_id' => $invoice->student_id,
        ])->exists()) {
            return false;
        }
        $receivable = DB::table('account_move_lines as lines')
            ->join('account_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('lines.move_id', $invoice->move_id)->where('lines.branch_id', $invoice->branch_id)
            ->where('accounts.branch_id', $invoice->branch_id)->where('accounts.code', '1200')->where('lines.credit', 0)
            ->value('lines.debit');
        $priorCredits = DB::table('invoice_credit_notes')->where('branch_id', $invoice->branch_id)->where('invoice_id', $invoice->id)->pluck('amount');
        $totalCredited = $priorCredits->sum(fn ($amount) => PaymentAmount::cents($amount) ?? 0);
        $additions = DB::table('annual_invoice_items')->where('invoice_id', $invoice->id)->where('kind', 'addition')->get();
        $added = 0;
        $moves = [];
        foreach ($additions as $item) {
            $amount = PaymentAmount::cents($item->amount);
            if ($amount === null || $amount <= 0 || (int) $item->branch_id !== (int) $invoice->branch_id
                || isset($moves[$item->move_id]) || ! DB::table('account_moves')->where([
                    'id' => $item->move_id, 'branch_id' => $invoice->branch_id, 'state' => 'posted', 'move_type' => 'entry',
                    'ref' => 'ADD-'.$invoice->invoice_number.'-'.$item->request_key, 'currency_code' => $invoice->currency_code,
                    'partner_type' => 'student', 'partner_id' => $invoice->student_id,
                ])->exists()) {
                return false;
            }
            $lines = DB::table('account_move_lines as lines')->join('account_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
                ->where(['lines.move_id' => $item->move_id, 'lines.branch_id' => $invoice->branch_id,
                    'accounts.branch_id' => $invoice->branch_id, 'lines.currency_code' => $invoice->currency_code])
                ->get(['accounts.code', 'lines.debit', 'lines.credit']);
            if ($lines->count() !== 2
                || ! $lines->contains(fn ($line) => $line->code === '1200' && PaymentAmount::cents($line->debit) === $amount && PaymentAmount::cents($line->credit) === 0)
                || ! $lines->contains(fn ($line) => $line->code === '4000' && PaymentAmount::cents($line->credit) === $amount && PaymentAmount::cents($line->debit) === 0)) {
                return false;
            }
            $moves[$item->move_id] = true;
            $added += $amount;
        }
        $originalAmount = PaymentAmount::cents($receivable);
        $net = PaymentAmount::cents($invoice->net_amount);

        return $originalAmount !== null && $net !== null && $originalAmount + $added - $totalCredited === $net;
    }

    private function academicYear(string $value): ?int
    {
        return preg_match('/\A([0-9]{4})-([0-9]{4})\z/', $value, $parts) && (int) $parts[2] === (int) $parts[1] + 1
            ? (int) $parts[1] : null;
    }

    private function invoice(int $branch, int $id): ?object
    {
        return DB::table('invoices')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
    }

    private function inBranch(int $branch, \Closure $operation): array
    {
        return DB::transaction(function () use ($branch, $operation) {
            DB::table('branches')->where('id', $branch)->lockForUpdate()->first();

            return $operation();
        }, 3);
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function audit(int $branch, int $user, string $action, string $type, int $id, array $payload): void
    {
        DB::table('audit_logs')->insert([
            'branch_id' => $branch, 'user_id' => $user, 'action' => $action, 'entity_type' => $type,
            'entity_id' => $id, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
