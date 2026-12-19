<?php

namespace App\Services\Accounting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BankPaymentService
{
    public function __construct(private JournalPostingService $ledger, private StudentCreditService $credits) {}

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
            $fields = ['currency_code' => $input['currency_code'], 'bank_account_ref' => $input['bank_account_ref']];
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
            $ref = trim($input['reference_no']);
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
            if (! self::isOpen($invoice)) {
                return $this->error('لا يمكن تسجيل سداد دون فاتورة مفتوحة.');
            }

            $amount = PaymentAmount::cents($input['amount']);
            $ref = trim($input['reference_no'] ?? '');
            if ($input['payment_channel'] === 'cash') {
                if ($ref !== '' && $this->referenceInUse($branch, $ref)) {
                    return $this->error('المرجع مستخدم مسبقاً. راجع العملية الموجودة.');
                }

                return $this->post($invoice, $amount, 'cash', $ref, $input['notes'] ?? null, $user);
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

    public function submitNotice(int $branch, int $invoiceId, array $input, int $guardian, \Closure $saveReceipt): array
    {
        return $this->inBranch($branch, function () use ($branch, $invoiceId, $input, $guardian, $saveReceipt) {
            $invoice = $this->invoice($branch, $invoiceId);
            if (! $invoice || ! self::isOpen($invoice)) {
                return $this->error('لا يمكن تسجيل إشعار سداد دون فاتورة مفتوحة.');
            }
            $ref = trim($input['reference_no']);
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
            $ref = trim($record->reference_no);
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
            if ($statements->count() !== 1) {
                return $this->error('يلزم بند كشف واحد لهذا المرجع في الفرع. البيانات المفقودة أو المتعددة تحتاج إلى مراجعة.');
            }
            $statement = $statements->first();
            if ($expectedStatementId !== (int) $statement->id
                || ! $this->isAvailable($statement) || $statement->reference_no !== $ref
                || $statement->currency_code !== $invoice->currency_code
                || PaymentAmount::cents($statement->amount) !== $amount) {
                return $this->error('تعذر تأكيد التطابق في المرجع والمبلغ والعملة، أو البند مستخدم مسبقاً. راجع السداد والكشف.');
            }

            $result = $this->post(
                $invoice,
                $amount,
                $isNotice ? 'bankak' : $record->payment_channel,
                $ref,
                $isNotice ? "اعتماد إشعار التحويل ({$record->bank_name})" : $record->notes,
                $user,
                (int) $statement->id,
                $isNotice ? $id : null,
            );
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

    private function post(object $invoice, int $amount, string $channel, string $ref, ?string $notes, ?int $user, ?int $statementId = null, ?int $noticeId = null): array
    {
        $remaining = self::remaining($invoice);
        if ($amount <= 0 || ($statementId === null && $amount > $remaining)) {
            return $this->error('المبلغ يتجاوز المتبقي على الفاتورة أو غير صالح.');
        }
        $branch = (int) $invoice->branch_id;
        $now = now();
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
            'notes' => $notes, 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($excess > 0) {
            $move = $this->ledger->postMove($branch, 'BNK', 'entry', $now->toDateString(), $invoice->currency_code, [
                ['account_code' => '1020', 'debit' => $decimal, 'credit' => 0],
                ['account_code' => '1200', 'debit' => 0, 'credit' => PaymentAmount::decimal($allocated)],
                ['account_code' => '2300', 'debit' => 0, 'credit' => PaymentAmount::decimal($excess)],
            ], $receipt, 'student', (int) $invoice->student_id);
            $this->credits->createEntry($invoice, 'bank_payment', $payment, $move, $excess);
        } else {
            $move = $this->ledger->postPaymentMove(
                $branch, $decimal, $now->toDateString(), $invoice->currency_code,
                $channel === 'cash' ? 'CSH' : 'BNK', $receipt, (int) $invoice->student_id,
            );
        }
        DB::table('payments')->where('id', $payment)->update(['move_id' => $move]);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'paid_amount' => PaymentAmount::decimal($newPaid), 'status' => $status, 'updated_at' => $now,
        ]);
        if ($statementId !== null) {
            DB::table('bank_statements')->where('id', $statementId)->update([
                'match_status' => 'matched', 'matched_payment_id' => $payment, 'reconciled' => true,
                'move_id' => $move, 'confirmed_at' => $now, 'confirmed_by' => $user, 'updated_at' => $now,
            ]);
            DB::table('bank_reconciliation_matches')->insert([
                'branch_id' => $branch, 'bank_statement_id' => $statementId, 'payment_id' => $payment,
                'payment_notice_id' => $noticeId, 'matched_amount' => $decimal, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->audit($branch, $user, $statementId === null ? 'payment_recorded' : 'bank_payment_confirmed', 'payment', $payment, [
            'invoice_id' => $invoice->id, 'receipt_number' => $receipt, 'statement_id' => $statementId,
            'payment_notice_id' => $noticeId, 'move_id' => $move, 'reference_no' => $ref, 'amount' => $decimal,
        ]);

        return [
            'payment_id' => $payment, 'receipt_number' => $receipt, 'status' => $status,
            'paid_amount' => $newPaid / 100, 'remaining_amount' => ($remaining - $allocated) / 100,
            'student_credit_amount' => PaymentAmount::decimal($excess),
        ];
    }

    public function import(int $branch, string $bank, string $account, string $currency, array $entries, ?int $user): array
    {
        return $this->inBranch($branch, function () use ($branch, $bank, $account, $currency, $entries, $user) {
            $seen = [];
            $repeated = 0;
            foreach ($entries as $entry) {
                $ref = trim($entry['reference_no']);
                $amount = PaymentAmount::cents($entry['amount']);
                $date = $entry['transaction_date'];
                $existing = $this->byReference('bank_statements', $branch, $ref)->get()->first(fn ($row) => $row->reference_no === $ref
                    && $row->bank_name === $bank && $row->bank_account_ref === $account && $row->currency_code === $currency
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
        foreach ($rows as $row) {
            if ($row->confirmed_at && $row->match_status === 'matched' && $row->matched_payment_id && $row->move_id && $row->reconciled) {
                continue;
            }
            if ($this->isAvailable($row) && trim($row->reference_no) !== '') {
                $available->push($row);
            }
            $row->match_status = 'review';
        }

        // Bound the number of list-view queries even when a branch has years of statement rows.
        foreach ($available->groupBy('branch_id') as $branch => $branchRows) {
            foreach ($branchRows->groupBy(fn ($row) => $this->refKey($row->reference_no))->chunk(250) as $chunk) {
                $byRef = fn (string $table) => DB::table($table)->where('branch_id', $branch)
                    ->whereIn(DB::raw('UPPER(TRIM(reference_no))'), $chunk->keys()->map(fn ($reference) => (string) $reference)->all());
                $group = fn ($row) => $this->refKey($row->reference_no);
                $statements = $byRef('bank_statements')->whereNull('excluded_at')->get()->groupBy($group);
                $posted = $byRef('payments')->get(['reference_no'])->groupBy($group);
                $drafts = $byRef('pending_bank_payments')->whereNull('cancelled_at')->get()->groupBy($group);
                $notices = $byRef('payment_notices')->whereIn('status', ['pending', 'approved'])->get()->groupBy($group);
                $invoices = DB::table('invoices')->where('branch_id', $branch)->whereIn('id',
                    $drafts->flatten(1)->merge($notices->flatten(1))->pluck('invoice_id')->unique(),
                )->get()->keyBy('id');

                foreach ($chunk as $reference => $candidates) {
                    if ($statements->get($reference)?->count() !== 1 || $posted->has($reference)) {
                        continue;
                    }
                    $bank = $candidates->first();
                    $draft = $drafts->get($reference, collect());
                    $notice = $notices->get($reference, collect());
                    if ($draft->count() + $notice->count() > 1) {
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
                        || trim($record->reference_no) !== $bank->reference_no || ! $amount
                        || ($draft->isNotEmpty() && $record->payment_id !== null) || ($notice->isNotEmpty() && $record->status !== 'pending')) {
                        continue;
                    }
                    $bank->match_status = PaymentAmount::cents($bank->amount) === $amount ? 'ready' : 'amount_mismatch';
                    if ($bank->match_status === 'ready') {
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
        foreach ($notices->where('status', 'pending')->groupBy('branch_id') as $branch => $branchNotices) {
            $references = $branchNotices->pluck('reference_no')->map(fn ($ref) => $this->refKey($ref))->unique();
            foreach ($references->chunk(250) as $chunk) {
                $rows = DB::table('bank_statements')->where('branch_id', $branch)
                    ->whereIn(DB::raw('UPPER(TRIM(reference_no))'), $chunk->values())->get();
                foreach ($this->classify($rows)->where('match_status', 'ready') as $row) {
                    if ($row->candidate_notice_id) {
                        $evidence->put($row->candidate_notice_id, [
                            'id' => $row->id, 'bank_name' => $row->bank_name, 'bank_account_ref' => $row->bank_account_ref,
                            'amount' => $row->amount, 'currency_code' => $row->currency_code,
                            'transaction_date' => $row->transaction_date, 'reference_no' => $row->reference_no,
                            'candidate_student_credit' => $row->candidate_student_credit,
                            'candidate_applied_amount' => $row->candidate_applied_amount,
                        ]);
                    }
                }
            }
        }

        return $notices->map(function ($notice) use ($evidence) {
            $notice->statement_candidate = $evidence->get($notice->id);

            return $notice;
        });
    }

    public static function summarize(Collection $rows): array
    {
        return array_replace(array_fill_keys(['matched', 'unmatched', 'amount_mismatch', 'ready', 'review'], 0),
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
        return DB::table($table)->where('branch_id', $branch)->whereRaw('UPPER(TRIM(reference_no)) = ?', [$this->refKey($ref)]);
    }

    private function refKey(string $ref): string
    {
        return strtoupper(trim($ref));
    }

    private function referenceInUse(int $branch, string $ref, ?string $exceptTable = null, ?int $exceptId = null): bool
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
