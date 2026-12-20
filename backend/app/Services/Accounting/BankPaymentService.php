<?php

namespace App\Services\Accounting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BankPaymentService
{
    public function __construct(private JournalPostingService $ledger, private StudentCreditService $credits, private PeriodLockService $periods) {}

    public function excludeStatement(int $branch, int $id, int $user, string $reason): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $reason) {
            $row = DB::table('bank_statements')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $row || ! $this->isUnlinked($row) || $row->excluded_at !== null) {
                return $this->error('لا يمكن استبعاد بند مستخدم أو سبق استبعاده.');
            }
            DB::table('bank_statements')->where('id', $id)->update([
                'excluded_at' => now(), 'excluded_by' => $user, 'exclusion_reason' => $reason, 'updated_at' => now(),
            ]);
            $this->audit($branch, $user, 'bank_statement_excluded', 'bank_statement', $id, ['reason' => $reason]);

            return [];
        });
    }

    public function restoreStatement(int $branch, int $id, int $user, string $reason): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $reason) {
            $row = DB::table('bank_statements')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $row || ! $this->isUnlinked($row) || $row->excluded_at === null) {
                return $this->error('لا يوجد بند مستبعد صالح للاسترجاع.');
            }
            DB::table('bank_statements')->where('id', $id)->update([
                'excluded_at' => null, 'excluded_by' => null, 'exclusion_reason' => null, 'updated_at' => now(),
            ]);
            $this->audit($branch, $user, 'bank_statement_restored', 'bank_statement', $id, ['reason' => $reason]);

            return [];
        });
    }

    public function completeLegacyEvidence(int $branch, int $id, int $user, array $input): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $input) {
            $row = DB::table('bank_statements')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $row || ! $this->isUnlinked($row) || $row->excluded_at !== null
                || $row->currency_code !== null || $row->bank_account_ref !== null) {
                return $this->error('لا يمكن استكمال بيانات بند مستخدم أو مستبعد أو له حساب/عملة مثبتة.');
            }
            // Existing posted collections cannot become new candidates via a metadata correction.
            if ($this->byReference('payments', $branch, $row->reference_no)->exists()) {
                return $this->error('توجد دفعة مرحّلة بهذا المرجع. اترك البند في المراجعة ولا تعد تسجيل السداد.');
            }
            $fields = ['currency_code' => $input['currency_code'], 'bank_account_ref' => BankIdentifiers::statementAccountReference($input['bank_account_ref'])];
            DB::table('bank_statements')->where('id', $id)->update($fields + ['updated_at' => now()]);
            $this->audit($branch, $user, 'bank_legacy_evidence_completed', 'bank_statement', $id, $fields + ['reason' => $input['reason']]);

            return [];
        });
    }

    public function reviseDirectDraft(int $branch, int $id, int $user, array $input): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $input) {
            $draft = DB::table('pending_bank_payments')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $draft || $draft->payment_id !== null || $draft->cancelled_at !== null) {
                return $this->error('لا يمكن تصحيح سداد مرحّل أو ملغى.');
            }
            $invoice = $this->invoice($branch, (int) $input['invoice_id']);
            $ref = BankIdentifiers::reference($input['reference_no']);
            if (! $invoice || ! self::isOpen($invoice) || $ref === '' || $this->referenceInUse($branch, $ref, 'pending_bank_payments', $id)) {
                return $this->error('يلزم مرجع غير مكرر وفاتورة مفتوحة في الفرع نفسه.');
            }
            $after = [
                'invoice_id' => $invoice->id, 'reference_no' => $ref,
                'amount' => PaymentAmount::decimal(PaymentAmount::cents($input['amount'])),
            ];
            DB::table('pending_bank_payments')->where('id', $id)->update($after + ['updated_at' => now()]);
            $this->audit($branch, $user, 'bank_direct_draft_revised', 'pending_bank_payment', $id, [
                'before' => ['invoice_id' => $draft->invoice_id, 'reference_no' => $draft->reference_no, 'amount' => $draft->amount],
                'after' => $after, 'reason' => $input['reason'],
            ]);

            return [];
        });
    }

    public function cancelDirectDraft(int $branch, int $id, int $user, string $reason): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $reason) {
            $updated = DB::table('pending_bank_payments')->where('branch_id', $branch)->where('id', $id)
                ->whereNull('payment_id')->whereNull('cancelled_at')->update([
                    'cancelled_at' => now(), 'cancelled_by' => $user, 'cancellation_reason' => $reason, 'updated_at' => now(),
                ]);
            if (! $updated) {
                return $this->error('لا يمكن إلغاء سداد مرحّل أو مُلغى.');
            }
            $this->audit($branch, $user, 'bank_direct_draft_cancelled', 'pending_bank_payment', $id, ['reason' => $reason]);

            return [];
        });
    }

    public function recordDirect(int $branch, int $invoiceId, array $input, ?int $user): array
    {
        return $this->inBranch($branch, function () use ($branch, $invoiceId, $input, $user) {
            $invoice = $this->invoice($branch, $invoiceId);
            if (! $invoice) {
                return $this->error('الفاتورة غير موجودة في هذا الفرع.', 404);
            }
            $amount = PaymentAmount::cents($input['amount']);
            $ref = BankIdentifiers::reference($input['reference_no'] ?? '');
            $key = isset($input['request_key']) ? strtolower($input['request_key']) : null;
            if ($input['payment_channel'] === 'cash') {
                if ($key !== null && ($seen = DB::table('payments')->where(['branch_id' => $branch, 'cash_request_key' => $key])->first())) {
                    return $this->cashReplay($seen, $invoice, $amount, $ref, $input['notes'] ?? null);
                }
                if ($ref === '' && $key === null) {
                    return $this->error('يلزم مفتاح محاولة محفوظ أو رقم مرجع فريد لهذا القبض النقدي. لا تعِد تسجيل قبض سبق حفظه.');
                }
                if ($ref !== '' && $this->referenceInUse($branch, $ref)) {
                    return $this->error('المرجع مستخدم مسبقاً. راجع العملية الموجودة.');
                }
                if (! self::isOpen($invoice)) {
                    return $this->error('لا يمكن تسجيل سداد دون فاتورة مفتوحة.');
                }

                return $this->post($invoice, $amount, 'cash', $ref, $input['notes'] ?? null, $user, cashKey: $key);
            }
            if (! self::isOpen($invoice)) {
                return $this->error('لا يمكن تسجيل سداد دون فاتورة مفتوحة.');
            }
            if ($ref === '' || $this->referenceInUse($branch, $ref)) {
                return $this->error('المرجع البنكي مطلوب وغير مكرر. راجع العملية الموجودة قبل إعادة التسجيل.');
            }

            $id = DB::table('pending_bank_payments')->insertGetId([
                'branch_id' => $branch,
                'invoice_id' => $invoiceId,
                'amount' => PaymentAmount::decimal($amount),
                'payment_channel' => $input['payment_channel'],
                'reference_no' => $ref,
                'notes' => $input['notes'] ?? null,
                'recorded_by' => $user,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($branch, $user, 'bank_payment_recorded', 'pending_bank_payment', $id, ['reference_no' => $ref]);

            return [
                'pending_payment_id' => $id,
                'status' => 'pending_match',
                'message' => 'تم تسجيل السداد للمراجعة. لم يُرحّل إلى الحسابات بعد.',
            ];
        });
    }

    private function cashReplay(object $seen, object $invoice, int $amount, string $ref, ?string $notes): array
    {
        if ((int) $seen->invoice_id !== (int) $invoice->id || $seen->payment_channel !== 'cash'
            || PaymentAmount::cents($seen->amount) !== $amount || BankIdentifiers::reference($seen->reference_no ?? '') !== $ref
            || $seen->notes !== $notes || ! $seen->move_id) {
            return $this->error('مفتاح محاولة القبض مستخدم سابقاً لبيانات مختلفة.');
        }

        return ['payment_id' => $seen->id, 'receipt_number' => $seen->receipt_number, 'status' => $invoice->status,
            'paid_amount' => (PaymentAmount::cents($invoice->paid_amount) ?? 0) / 100, 'remaining_amount' => self::remaining($invoice) / 100,
            'student_credit_amount' => '0.00', 'idempotent_replay' => true];
    }

    public function submitNotice(int $branch, int $invoiceId, array $input, int $guardian, \Closure $saveReceipt): array
    {
        return $this->inBranch($branch, function () use ($branch, $invoiceId, $input, $guardian, $saveReceipt) {
            $invoice = $this->invoice($branch, $invoiceId);
            if (! $invoice || ! self::isOpen($invoice)) {
                return $this->error('لا يمكن تسجيل إشعار سداد دون فاتورة مفتوحة.');
            }
            $ref = BankIdentifiers::reference($input['reference_no']);
            if ($ref === '' || $this->referenceInUse($branch, $ref)) {
                return $this->error('المرجع البنكي مطلوب وغير مكرر. راجع العملية الموجودة قبل إعادة التسجيل.');
            }
            $receipt = $saveReceipt();
            if (isset($receipt['error'])) {
                return $this->error($receipt['error']);
            }
            $id = DB::table('payment_notices')->insertGetId([
                'branch_id' => $branch,
                'invoice_id' => $invoiceId,
                'guardian_id' => $guardian,
                'amount' => PaymentAmount::decimal(PaymentAmount::cents($input['amount'])),
                'bank_name' => $input['bank_name'] ?? 'بنك الخرطوم - بنكك',
                'reference_no' => $ref,
                'receipt_image_path' => $receipt['path'] ?? null,
                'review_notes' => $input['review_notes'] ?? null,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['id' => $id, 'status' => 'pending', 'has_receipt_image' => isset($receipt['path']), 'reference_no' => $ref];
        });
    }

    public function rejectNotice(int $branch, int $id, ?int $user, ?string $reason): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $reason) {
            $updated = DB::table('payment_notices')->where('branch_id', $branch)->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected', 'reviewed_by' => $user, 'reviewed_at' => now(), 'updated_at' => now(),
                'review_notes' => $reason ?: 'تعذر التحقق من رقم المرجع',
            ]);
            if (! $updated) {
                return $this->error('تمت مراجعة هذا الإشعار مسبقاً.');
            }
            $this->audit($branch, $user, 'payment_notice_rejected', 'payment_notice', $id, []);

            return [];
        });
    }

    public function confirmNotice(int $branch, int $noticeId, int $statementId, ?int $user, int $expectedCredit = 0): array
    {
        return $this->confirm($branch, 'payment_notices', $noticeId, $user, $statementId, $expectedCredit);
    }

    public function confirmDirect(int $branch, int $draftId, int $statementId, ?int $user, int $expectedCredit = 0): array
    {
        return $this->confirm($branch, 'pending_bank_payments', $draftId, $user, $statementId, $expectedCredit);
    }

    private function confirm(int $branch, string $source, int $id, ?int $user, int $expectedStatementId, int $expectedCredit): array
    {
        return $this->inBranch($branch, function () use ($branch, $source, $id, $user, $expectedStatementId, $expectedCredit) {
            $isNotice = $source === 'payment_notices';
            $record = DB::table($source)->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $record || ($isNotice ? $record->status !== 'pending' : ($record->payment_id !== null || $record->cancelled_at !== null))) {
                return $this->error('لا يوجد سداد معلق للتأكيد، أو تمت مراجعته مسبقاً.');
            }
            $invoice = $this->invoice($branch, (int) $record->invoice_id);
            if (! $invoice || ! self::isOpen($invoice)) {
                return $this->error('الفاتورة غير مفتوحة أو لا تتبع لهذا الفرع. السداد يحتاج إلى مراجعة.');
            }
            $ref = BankIdentifiers::reference($record->reference_no);
            if ($ref === '') {
                return $this->error('رقم المرجع مفقود. السداد يحتاج إلى مراجعة.');
            }
            $amount = PaymentAmount::cents($record->amount);
            if (! $amount) {
                return $this->error('مبلغ السداد غير صالح. السداد يحتاج إلى مراجعة.');
            }
            $excess = max(0, $amount - self::remaining($invoice));
            if ($excess !== $expectedCredit || ($excess > 0 && ! $this->credits->hasOriginalInvoiceMove($invoice))) {
                return $this->error('راجع المبلغ المخصص للفاتورة والرصيد الدائن قبل التأكيد.');
            }

            if ($this->referenceInUse($branch, $ref, $source, $id)) {
                return $this->error('يوجد سداد آخر لنفس المرجع. لا يمكن تأكيد المطابقة قبل المراجعة.');
            }
            $statements = $this->statements($branch, $ref);
            $statement = $statements->first();
            if ($statements->count() !== 1) {
                return $this->error('يلزم بند كشف واحد لهذا المرجع في الفرع. لن يُرحّل السداد قبل مطابقة الكشف.');
            }
            if ($expectedStatementId !== (int) $statement->id
                || ! $this->isAvailable($statement) || BankIdentifiers::reference($statement->reference_no) !== $ref
                || $statement->currency_code !== $invoice->currency_code || PaymentAmount::cents($statement->amount) !== $amount) {
                return $this->error('تعذر تأكيد التطابق في المرجع والمبلغ والعملة، أو البند مستخدم مسبقاً. راجع السداد والكشف.');
            }
            $effective = $statement->transaction_date;
            if ($problem = $this->statementDateProblem($branch, $effective, $invoice)) {
                return $this->error($problem);
            }
            $statementId = (int) $statement->id;

            $result = $this->post(
                $invoice,
                $amount,
                $isNotice ? 'bankak' : $record->payment_channel,
                $ref,
                $isNotice ? "اعتماد إشعار التحويل ({$record->bank_name})" : $record->notes,
                $user,
                $statementId,
                $isNotice ? $id : null,
                effectiveOn: $effective,
            );
            if (isset($result['error'])) {
                return $result;
            }
            if ($isNotice) {
                DB::table($source)->where('id', $id)->update([
                    'status' => 'approved', 'reviewed_by' => $user, 'reviewed_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table($source)->where('id', $id)->update(['payment_id' => $result['payment_id'], 'updated_at' => now()]);
            }

            return $result + ['match_status' => 'matched', 'invoice_status' => $result['status']];
        });
    }

    private function post(object $invoice, int $amount, string $channel, string $ref, ?string $notes, ?int $user, ?int $statementId = null, ?int $noticeId = null, ?string $effectiveOn = null, ?string $cashKey = null): array
    {
        $remaining = self::remaining($invoice);
        if ($amount <= 0 || ($channel === 'cash' && $amount > $remaining)) {
            return $this->error('المبلغ يتجاوز المتبقي على الفاتورة أو غير صالح.');
        }
        $branch = (int) $invoice->branch_id;
        $now = now();
        $postedOn = $effectiveOn ?? $now->toDateString();
        $this->periods->assertPostingOpen($branch, $postedOn);
        // A larger random suffix avoids monthly collisions under normal collection volumes.
        $receipt = 'RCP-'.$now->format('ym').'-'.strtoupper(Str::random(12));
        $allocated = min($amount, $remaining);
        $excess = $amount - $allocated;
        $newPaid = PaymentAmount::cents($invoice->paid_amount) + $allocated;
        $status = $allocated === $remaining ? 'paid' : 'partial';
        $decimal = PaymentAmount::decimal($amount);
        $payment = DB::table('payments')->insertGetId([
            'branch_id' => $branch, 'invoice_id' => $invoice->id, 'receipt_number' => $receipt,
            'amount' => $decimal, 'applied_amount' => PaymentAmount::decimal($allocated), 'payment_channel' => $channel, 'reference_no' => $ref === '' ? null : $ref,
            'notes' => $notes, 'cash_request_key' => $cashKey, 'paid_at' => $effectiveOn === null ? $now : $postedOn.' 00:00:00', 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($excess > 0) {
            $move = $this->ledger->postMove($branch, 'BNK', 'entry', $postedOn, $invoice->currency_code, [
                ['account_code' => '1020', 'debit' => $decimal, 'credit' => 0],
                ['account_code' => '1200', 'debit' => 0, 'credit' => PaymentAmount::decimal($allocated)],
                ['account_code' => '2300', 'debit' => 0, 'credit' => PaymentAmount::decimal($excess)],
            ], $receipt, 'student', (int) $invoice->student_id);
            $this->credits->createEntry($invoice, 'bank_payment', $payment, $move, $excess);
        } else {
            $move = $this->ledger->postPaymentMove(
                $branch, $decimal, $postedOn, $invoice->currency_code,
                $channel === 'cash' ? 'CSH' : 'BNK', $receipt, (int) $invoice->student_id,
            );
        }
        DB::table('payments')->where('id', $payment)->update(['move_id' => $move]);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'paid_amount' => PaymentAmount::decimal($newPaid), 'status' => $status, 'updated_at' => $now,
        ]);
        if ($statementId !== null) {
            $this->linkStatement($branch, $statementId, $payment, $move, $noticeId, $decimal, $user);
        }
        $action = $statementId === null ? 'payment_recorded' : 'bank_payment_confirmed';
        $this->audit($branch, $user, $action, 'payment', $payment, [
            'invoice_id' => $invoice->id, 'receipt_number' => $receipt, 'statement_id' => $statementId,
            'payment_notice_id' => $noticeId, 'move_id' => $move, 'reference_no' => $ref, 'amount' => $decimal,
            'currency_code' => $invoice->currency_code, 'payment_date' => $postedOn,
        ]);

        return [
            'payment_id' => $payment, 'receipt_number' => $receipt, 'status' => $status,
            'paid_amount' => $newPaid / 100, 'remaining_amount' => ($remaining - $allocated) / 100,
            'student_credit_amount' => PaymentAmount::decimal($excess),
        ];
    }

    public function reconcileManualPayment(int $branch, int $statementId, int $expectedPaymentId, int $user): array
    {
        return $this->inBranch($branch, function () use ($branch, $statementId, $expectedPaymentId, $user) {
            $statement = DB::table('bank_statements')->where('branch_id', $branch)->where('id', $statementId)->lockForUpdate()->first();
            $candidate = $statement ? $this->classify(collect([$statement]))->first() : null;
            if (! $candidate || $candidate->match_status !== 'manual_link_ready' || (int) $candidate->manual_candidate_payment_id !== $expectedPaymentId) {
                return $this->error('لم يعد بند الكشف مطابقاً لسند التحصيل اليدوي، أو سبق ربطه.');
            }
            $amount = PaymentAmount::decimal(PaymentAmount::cents($statement->amount));
            $this->linkStatement($branch, $statementId, $expectedPaymentId, (int) $candidate->manual_candidate_move_id,
                (int) $candidate->manual_candidate_notice_id, $amount, $user);
            $this->audit($branch, $user, 'manual_bank_payment_reconciled', 'payment', $expectedPaymentId, [
                'statement_id' => $statementId, 'reference_no' => $statement->reference_no, 'amount' => $amount,
            ]);

            return ['payment_id' => $expectedPaymentId, 'match_status' => 'matched'];
        });
    }

    private function statementDateProblem(int $branch, string $date, object $invoice): ?string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $day || $day->format('Y-m-d') !== $date || $date > now()->toDateString()) {
            return 'تاريخ العملية في الكشف غير صالح أو مستقبلي. لا يمكن ترحيلها قبل تاريخها المثبت.';
        }
        try {
            $this->periods->assertPostingOpen($branch, $date);
        } catch (ValidationException) {
            return 'تاريخ العملية يقع في فترة مقفولة. أحل البند إلى الإدارة المالية دون تغيير تاريخ القيد تلقائياً.';
        }

        // We must not silently allocate a historical deposit using a later invoice balance.
        $issue = DB::table('account_moves')->where(['id' => $invoice->move_id, 'branch_id' => $branch,
            'currency_code' => $invoice->currency_code, 'state' => 'posted'])->value('date');
        if ($issue !== null && $date < $issue) {
            return 'تاريخ الإيداع أقدم من إصدار الفاتورة. راجع الدفعة المقدّمة قبل تخصيصها لهذه الفاتورة.';
        }
        $affectsInvoice = ['payments', 'annual_invoice_items', 'invoice_credit_notes', 'student_credit_allocations'];
        $hasLaterMovement = DB::table('account_moves as history')->where(['history.branch_id' => $branch,
            'history.currency_code' => $invoice->currency_code, 'history.state' => 'posted'])->where('history.date', '>', $date)
            ->where(function ($q) use ($affectsInvoice, $invoice, $branch) {
                foreach ($affectsInvoice as $source) {
                    $q->orWhereIn('history.id', DB::table($source)->where(['branch_id' => $branch, 'invoice_id' => $invoice->id])->whereNotNull('move_id')->select('move_id'));
                }
            })->exists();
        if ($hasLaterMovement) {
            return 'توجد حركة أحدث على الفاتورة. راجع تخصيص الدفعة مع الإدارة المالية قبل الترحيل في تاريخ سابق.';
        }

        return null;
    }

    public static function accountingDateReview(?int $branch = null): Builder
    {
        return DB::table('bank_statements as statement')
            ->join('payments as p', 'p.id', '=', 'statement.matched_payment_id')
            ->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->join('account_moves as m', 'm.id', '=', 'p.move_id')
            ->whereColumn('statement.branch_id', 'p.branch_id')->whereColumn('i.branch_id', 'p.branch_id')
            ->whereColumn('m.branch_id', 'p.branch_id')->whereColumn('statement.move_id', 'm.id')
            ->whereColumn('statement.currency_code', 'm.currency_code')->whereColumn('i.currency_code', 'm.currency_code')
            ->whereNotNull('statement.confirmed_at')->where('m.state', 'posted')->whereColumn('statement.transaction_date', '!=', 'm.date')
            ->when($branch !== null, fn ($q) => $q->where('p.branch_id', $branch))
            ->select('statement.id as statement_id', 'statement.transaction_date', 'm.date as posted_date', 'm.currency_code', 'p.branch_id', 'p.amount', 'p.receipt_number');
    }

    private function linkStatement(int $branch, int $statement, int $payment, int $move, ?int $notice, string $amount, ?int $user): void
    {
        $now = now();
        DB::table('bank_statements')->where('id', $statement)->update([
            'match_status' => 'matched', 'matched_payment_id' => $payment, 'reconciled' => true,
            'move_id' => $move, 'confirmed_at' => $now, 'confirmed_by' => $user, 'updated_at' => $now,
        ]);
        DB::table('bank_reconciliation_matches')->insert([
            'branch_id' => $branch, 'bank_statement_id' => $statement, 'payment_id' => $payment,
            'payment_notice_id' => $notice, 'matched_amount' => $amount, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function import(int $branch, string $bank, string $account, string $currency, array $entries, ?int $user): array
    {
        return $this->inBranch($branch, function () use ($branch, $bank, $account, $currency, $entries, $user) {
            $account = BankIdentifiers::statementAccountReference($account);
            $seen = [];
            $repeated = 0;
            foreach ($entries as $entry) {
                $ref = BankIdentifiers::reference($entry['reference_no']);
                $amount = PaymentAmount::cents($entry['amount']);
                $date = $entry['transaction_date'];
                $existing = $this->byReference('bank_statements', $branch, $ref)->get()->first(fn ($row) => BankIdentifiers::reference($row->reference_no) === $ref
                    && $row->bank_name === $bank && BankIdentifiers::statementAccountReference($row->bank_account_ref ?? '') === $account && $row->currency_code === $currency
                    && $row->transaction_date === $date && PaymentAmount::cents($row->amount) === $amount);
                if ($existing) {
                    $repeated++;

                    continue;
                }
                $seen[] = DB::table('bank_statements')->insertGetId([
                    'branch_id' => $branch, 'bank_name' => $bank, 'bank_account_ref' => $account, 'currency_code' => $currency,
                    'reference_no' => $ref, 'amount' => PaymentAmount::decimal($amount), 'transaction_date' => $date,
                    'match_status' => 'unmatched', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $rows = DB::table('bank_statements')->whereIn('id', $seen)->get();
            $summary = self::summarize($this->classify($rows)) + ['repeated' => $repeated];
            $this->audit($branch, $user, 'bank_statement_imported_for_review', 'bank_statement', 0, $summary);

            return $summary;
        });
    }

    public function classify(Collection $rows): Collection
    {
        $available = collect();
        $otherIds = $rows->filter(fn ($row) => $row->confirmed_at && ! $row->matched_payment_id && $row->move_id)->pluck('id');
        $otherReceipts = $otherIds->isNotEmpty() && Schema::hasTable('other_revenue_receipts')
            ? DB::table('other_revenue_receipts')->where('state', 'posted')->whereIntegerInRaw('bank_statement_id', $otherIds)
                ->get(['bank_statement_id', 'branch_id', 'move_id', 'receipt_number'])->keyBy('bank_statement_id')
            : collect();
        foreach ($rows as $row) {
            $otherReceipt = $otherReceipts->get($row->id);
            if ($otherReceipt && $row->confirmed_at && $row->reconciled && $row->match_status === 'matched'
                && (int) $otherReceipt->branch_id === (int) $row->branch_id && (int) $otherReceipt->move_id === (int) $row->move_id) {
                $row->other_revenue_receipt_number = $otherReceipt->receipt_number;

                continue;
            }
            if ($row->confirmed_at && $row->match_status === 'matched' && $row->matched_payment_id && $row->move_id && $row->reconciled) {
                continue;
            }
            if ($this->isAvailable($row) && BankIdentifiers::reference($row->reference_no) !== '') {
                $available->push($row);
            }
            $row->match_status = 'review';
        }

        // Bound the number of list-view queries even when a branch has years of statement rows.
        foreach ($available->groupBy('branch_id') as $branch => $branchRows) {
            foreach ($branchRows->groupBy(fn ($row) => $this->refKey($row->reference_no))->chunk(250) as $chunk) {
                $byRef = fn (string $table) => DB::table($table)->where('branch_id', $branch)
                    ->whereIn(DB::raw(BankIdentifiers::referenceKeySql()), $chunk->keys()->map(fn ($reference) => (string) $reference)->all());
                $group = fn ($row) => $this->refKey($row->reference_no);
                $statements = $byRef('bank_statements')->whereNull('excluded_at')->get()->groupBy($group);
                $posted = $byRef('payments')->get(['id', 'invoice_id', 'reference_no', 'amount', 'move_id', 'receipt_number'])->groupBy($group);
                $postedPayments = $posted->flatten(1);
                $moves = DB::table('account_moves')->where('branch_id', $branch)->where('state', 'posted')
                    ->whereIn('id', $postedPayments->pluck('move_id')->filter())->get(['id', 'currency_code'])->keyBy('id');
                $linkedPayments = DB::table('bank_reconciliation_matches')->where('branch_id', $branch)
                    ->whereIn('payment_id', $postedPayments->pluck('id'))->pluck('payment_id')->flip();
                $drafts = $byRef('pending_bank_payments')->whereNull('cancelled_at')->get()->groupBy($group);
                $notices = $byRef('payment_notices')->whereIn('status', ['pending', 'approved'])->get()->groupBy($group);
                $invoices = DB::table('invoices')->where('branch_id', $branch)->whereIn('id',
                    $drafts->flatten(1)->merge($notices->flatten(1))->pluck('invoice_id')->unique(),
                )->get()->keyBy('id');

                foreach ($chunk as $reference => $candidates) {
                    if ($statements->get($reference)?->count() !== 1) {
                        continue;
                    }
                    $bank = $candidates->first();
                    $draft = $drafts->get($reference, collect());
                    $notice = $notices->get($reference, collect());
                    if ($draft->count() + $notice->count() > 1) {
                        continue;
                    }
                    if ($posted->has($reference)) {
                        $confirmed = $notice->first();
                        $payments = $posted->get($reference);
                        $payment = $payments->first();
                        $move = $moves->get($payment->move_id);
                        if ($payments->count() === 1 && $confirmed && $confirmed->status === 'approved'
                            && (int) $confirmed->manual_payment_id === (int) $payment->id && $move
                            && (int) $payment->invoice_id === (int) $confirmed->invoice_id && ! $linkedPayments->has($payment->id)
                            && BankIdentifiers::reference($bank->reference_no) === BankIdentifiers::reference($payment->reference_no) && $bank->currency_code === $move->currency_code
                            && PaymentAmount::cents($payment->amount) > 0
                            && PaymentAmount::cents($bank->amount) === PaymentAmount::cents($payment->amount)
                            && ($confirmed->manual_account_ref === null || BankIdentifiers::statementAccountReference($confirmed->manual_account_ref) === BankIdentifiers::statementAccountReference($bank->bank_account_ref))) {
                            $bank->match_status = 'manual_link_ready';
                            $bank->manual_candidate_notice_id = $confirmed->id;
                            $bank->manual_candidate_payment_id = $payment->id;
                            $bank->manual_candidate_move_id = $move->id;
                            $bank->manual_candidate_receipt = $payment->receipt_number;
                        }

                        continue;
                    }
                    $record = $draft->first() ?? $notice->first();
                    if (! $record) {
                        $bank->match_status = 'unmatched';

                        continue;
                    }
                    $invoice = $invoices->get($record->invoice_id);
                    $amount = PaymentAmount::cents($record->amount);
                    if (! $invoice || ! self::isOpen($invoice) || $bank->currency_code !== $invoice->currency_code
                        || BankIdentifiers::reference($record->reference_no) !== BankIdentifiers::reference($bank->reference_no) || ! $amount
                        || ($draft->isNotEmpty() && $record->payment_id !== null) || ($notice->isNotEmpty() && $record->status !== 'pending')) {
                        continue;
                    }
                    $bank->match_status = PaymentAmount::cents($bank->amount) === $amount ? 'ready' : 'amount_mismatch';
                    if ($bank->match_status === 'ready') {
                        if ($problem = $this->statementDateProblem((int) $branch, $bank->transaction_date, $invoice)) {
                            $bank->match_status = 'review';
                            $bank->accounting_date_issue = $problem;
                            continue;
                        }
                        $remaining = self::remaining($invoice);
                        $excess = max(0, $amount - $remaining);
                        if ($excess > 0 && ! $this->credits->hasOriginalInvoiceMove($invoice)) {
                            $bank->match_status = 'review';
                            continue;
                        }
                        $bank->candidate_student_credit = PaymentAmount::decimal($excess);
                        $bank->candidate_applied_amount = PaymentAmount::decimal(min($amount, $remaining));
                        $bank->candidate_invoice_number = $invoice->invoice_number;
                        $bank->candidate_invoice_id = $invoice->id;
                        $bank->candidate_notice_id = $notice->first()?->id;
                        $bank->pending_payment_id = $draft->first()?->id;
                    }
                }
            }
        }

        return $rows;
    }

    public function withNoticeEvidence(Collection $notices): Collection
    {
        $evidence = collect();
        $manualLinks = collect();
        $dateIssues = collect();
        $manualCandidates = $notices->filter(fn ($notice) => $notice->status === 'pending' || $notice->manual_payment_id !== null);
        foreach ($manualCandidates->groupBy('branch_id') as $branch => $branchNotices) {
            $references = $branchNotices->pluck('reference_no')->map(fn ($ref) => $this->refKey($ref))->unique();
            foreach ($references->chunk(250) as $chunk) {
                $rows = DB::table('bank_statements')->where('branch_id', $branch)->whereNull('excluded_at')
                    ->whereIn(DB::raw(BankIdentifiers::referenceKeySql()), $chunk->values())->get();
                foreach ($this->classify($rows) as $row) {
                    if (isset($row->accounting_date_issue)) {
                        $dateIssues->put($branch.':'.$this->refKey($row->reference_no), $row->accounting_date_issue);
                    }
                    $details = [
                        'id' => $row->id, 'bank_name' => $row->bank_name, 'bank_account_ref' => $row->bank_account_ref,
                        'amount' => $row->amount, 'currency_code' => $row->currency_code,
                        'transaction_date' => $row->transaction_date, 'reference_no' => $row->reference_no,
                    ];
                    if ($row->match_status === 'ready' && $row->candidate_notice_id) {
                        $evidence->put($row->candidate_notice_id, $details + [
                            'candidate_student_credit' => $row->candidate_student_credit,
                            'candidate_applied_amount' => $row->candidate_applied_amount,
                        ]);
                    } elseif ($row->match_status === 'manual_link_ready') {
                        $manualLinks->put($row->manual_candidate_notice_id, $details + [
                            'payment_id' => $row->manual_candidate_payment_id, 'receipt_number' => $row->manual_candidate_receipt,
                        ]);
                    }
                }
            }
        }
        $reconciled = DB::table('bank_reconciliation_matches as links')
            ->join('bank_statements as statements', 'statements.id', '=', 'links.bank_statement_id')
            ->whereColumn('links.branch_id', 'statements.branch_id')->whereNotNull('statements.confirmed_at')
            ->whereIn('links.payment_notice_id', $notices->where('status', 'approved')->pluck('id'))
            ->pluck('links.payment_notice_id')->flip();

        return $notices->map(function ($notice) use ($evidence, $manualLinks, $dateIssues, $reconciled) {
            $notice->statement_candidate = $evidence->get($notice->id);
            $notice->manual_link_candidate = $manualLinks->get($notice->id);
            $notice->match_confirmed = $reconciled->has($notice->id);
            $notice->manual_confirmation = null; // Compatibility for clients that previously offered immediate posting.
            $notice->accounting_date_issue = $dateIssues->get($notice->branch_id.':'.$this->refKey($notice->reference_no));

            return $notice;
        });
    }

    public static function unlinkedManualNotices(): Builder
    {
        return DB::table('payment_notices as notices')->where('notices.status', 'approved')->whereNotNull('notices.manual_payment_id')
            ->whereNotExists(function (Builder $links) {
                $links->selectRaw('1')->from('bank_reconciliation_matches as links')
                    ->whereColumn('links.branch_id', 'notices.branch_id')->whereColumn('links.payment_id', 'notices.manual_payment_id');
            });
    }

    public static function summarize(Collection $rows): array
    {
        return array_replace(array_fill_keys(['matched', 'unmatched', 'amount_mismatch', 'ready', 'review', 'manual_link_ready'], 0),
            $rows->countBy('match_status')->all());
    }

    public static function isOpen(object $invoice): bool
    {
        return in_array($invoice->status, ['unpaid', 'partial'], true)
            && ($invoice->state ?? null) === 'posted' && self::remaining($invoice) > 0;
    }

    private static function remaining(object $invoice): int
    {
        $net = PaymentAmount::cents($invoice->net_amount);
        $paid = PaymentAmount::cents($invoice->paid_amount);

        return $net === null || $paid === null ? 0 : $net - $paid;
    }

    private function isAvailable(object $statement): bool
    {
        return $statement->excluded_at === null && $statement->currency_code !== null
            && ! empty($statement->bank_account_ref) && $this->isUnlinked($statement);
    }

    private function isUnlinked(object $statement): bool
    {
        return $statement->confirmed_at === null && $statement->match_status !== 'matched'
            && ! $statement->matched_payment_id && ! $statement->reconciled && ! $statement->move_id;
    }

    private function invoice(int $branch, int $id): ?object
    {
        return DB::table('invoices')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
    }

    private function statements(int $branch, string $ref): Collection
    {
        return $this->byReference('bank_statements', $branch, $ref)->whereNull('excluded_at')->get();
    }

    private function byReference(string $table, int $branch, string $ref): Builder
    {
        // Include legacy whitespace variants in conflict checks. Never silently pick the first.
        return DB::table($table)->where('branch_id', $branch)->whereRaw(BankIdentifiers::referenceKeySql().' = ?', [$this->refKey($ref)]);
    }

    private function refKey(string $ref): string
    {
        return BankIdentifiers::referenceKey($ref);
    }

    private function referenceInUse(int $branch, string $ref, ?string $exceptTable = null, ?int $exceptId = null): bool
    {
        return $this->hasStudentReference($branch, $ref, $exceptTable, $exceptId)
            || (Schema::hasTable('other_revenue_receipts') && DB::table('other_revenue_receipts')->where([
                'branch_id' => $branch, 'channel' => 'bank', 'state' => 'posted', 'active_reference_key' => $this->refKey($ref),
            ])->exists());
    }

    public function hasStudentReference(int $branch, string $ref, ?string $exceptTable = null, ?int $exceptId = null): bool
    {
        foreach (['payment_notices', 'pending_bank_payments', 'payments'] as $table) {
            $query = $this->byReference($table, $branch, $ref);
            if ($table === 'pending_bank_payments') {
                $query->whereNull('cancelled_at');
            }
            if ($table === 'payment_notices') {
                $query->whereIn('status', ['pending', 'approved']);
            }
            if ($exceptTable === $table) {
                $query->where('id', '!=', $exceptId);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    private function inBranch(int $branch, \Closure $operation): array
    {
        // All entry/import/reconciliation writes take the same branch lock before reference checks.
        return DB::transaction(function () use ($branch, $operation) {
            DB::table('branches')->where('id', $branch)->lockForUpdate()->first();

            return $operation();
        }, 3);
    }

    private function error(string $message, int $code = 422): array
    {
        return ['error' => $message, 'code' => $code];
    }

    private function audit(int $branch, ?int $user, string $action, string $type, int $id, array $payload): void
    {
        DB::table('audit_logs')->insert([
            'branch_id' => $branch, 'user_id' => $user, 'action' => $action, 'entity_type' => $type,
            'entity_id' => $id, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
