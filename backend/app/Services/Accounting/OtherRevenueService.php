<?php

namespace App\Services\Accounting;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OtherRevenueService
{
    public const CHANNELS = ['cash' => 'نقداً', 'bank' => 'تحويل بنكي'];

    public const STATES = ['draft' => 'مسودة', 'posted' => 'مرحّل', 'discarded' => 'مسودة ملغاة'];

    public const REGISTER_STATES = self::STATES + ['reversed' => 'معكوس محاسبياً'];

    public function __construct(private readonly JournalPostingService $journal, private readonly BankPaymentService $bank) {}

    public static function query(?int $branch): Builder
    {
        return DB::table('other_revenue_receipts')->when($branch !== null, fn (Builder $q) => $q->where('other_revenue_receipts.branch_id', $branch));
    }

    public static function filterDates(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query->when($from !== null, fn (Builder $q) => $q->where('received_on', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('received_on', '<=', $to));
    }

    public static function totals(?int $branch, ?string $from = null, ?string $to = null): Collection
    {
        return OtherRevenueCorrectionService::rollup($branch, $from, $to);
    }

    public static function createRules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'channel' => ['required', 'in:'.implode(',', array_keys(self::CHANNELS))],
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'currency_code' => ['required', 'regex:/^[A-Z]{3}$/D'],
            'source' => ['required', 'string', 'max:180'],
            'reference_no' => ['required', 'string', 'max:64', 'regex:/\A[\p{L}\p{N}][\p{L}\p{N} ._\/-]*\z/u'],
            'document_reference' => ['nullable', 'string', 'max:100'],
            'evidence' => ['nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:2048'],
            'operating_only' => ['required', 'accepted'],
            'request_key' => ['required', 'uuid'],
        ];
    }

    public function create(Request $request, int $branchId, int $actor, string $actorName, array $input): int
    {
        $evidence = isset($input['evidence']) ? [
            'mime_type' => $input['evidence']->getMimeType(),
            'content_base64' => base64_encode($input['evidence']->getContent()),
        ] : null;
        $reference = BankIdentifiers::reference($input['reference_no']);
        $key = BankIdentifiers::referenceKey($reference);
        $attributes = [
            'category_id' => (int) $input['category_id'], 'channel' => $input['channel'],
            'document_reference' => $input['document_reference'] ?? null,
            'received_on' => $input['received_on'], 'currency_code' => $input['currency_code'],
            'amount_cents' => PaymentAmount::cents($input['amount']),
            'source' => $input['source'], 'reference_no' => $reference,
        ];

        return DB::transaction(function () use ($request, $branchId, $actor, $actorName, $input, $attributes, $key, $evidence) {
            $branch = DB::table('branches')->where('id', $branchId)->lockForUpdate()->firstOrFail();
            $seen = self::query($branchId)->where('created_by', $actor)->where('request_key', $input['request_key'])->first();
            if ($seen) {
                $saved = (array) DB::table('other_revenue_evidence')->where('receipt_id', $seen->id)
                    ->first(['mime_type', 'content_base64']);
                foreach ($attributes as $field => $value) {
                    if ((string) $seen->$field !== (string) $value) {
                        $this->reject('request_key', 'هذه المحاولة تخص مسودة محفوظة ببيانات مختلفة. افتح السجل قبل إعادة الإدخال.');
                    }
                }
                if ($saved !== ($evidence ?? [])) {
                    $this->reject('request_key', 'هذه المحاولة تخص مسودة محفوظة بمرفق مختلف. افتح السجل قبل إعادة الإدخال.');
                }

                return (int) $seen->id;
            }
            $category = OtherRevenueCategoryService::lookup($attributes['category_id']);
            if (! $category?->is_active) {
                $this->reject('category_id', 'اختر تصنيف إيراد نشطاً من القائمة.');
            }
            $this->assertEvidence((bool) $category->is_external, $attributes['document_reference'], $evidence !== null);
            $this->assertCurrency($branch, $attributes['currency_code']);
            app(PeriodLockService::class)->assertPostingOpen($branchId, $attributes['received_on']);
            if (self::query($branchId)->where(['channel' => $attributes['channel'], 'active_reference_key' => $key])->exists()) {
                $this->reject('reference_no', 'هذا المرجع مسجل بالفعل في هذا الفرع وطريقة القبض. راجع السند الموجود.');
            }
            $id = self::query($branchId)->insertGetId($attributes + [
                'branch_id' => $branchId, 'active_reference_key' => $key, 'request_key' => $input['request_key'],
                'created_by' => $actor, 'created_by_name' => $actorName, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($evidence !== null) {
                DB::table('other_revenue_evidence')->insert(['receipt_id' => $id] + $evidence);
            }
            AuditLogger::logAction($request, 'other_revenue_drafted', 'other_revenue_receipt', $id, [
                'category_id' => $attributes['category_id'], 'external_party' => (bool) $category->is_external, 'channel' => $attributes['channel'], 'evidence_attached' => $evidence !== null,
            ], $branchId);

            return $id;
        }, 3);
    }

    public function matchingStatement(object $receipt): ?object
    {
        if ($receipt->channel !== 'bank' || $receipt->state !== 'draft'
            || $this->bank->hasStudentReference($receipt->branch_id, $receipt->reference_no)) {
            return null;
        }
        $statements = DB::table('bank_statements')->where('branch_id', $receipt->branch_id)
            ->whereRaw(BankIdentifiers::referenceKeySql().' = ?', [BankIdentifiers::referenceKey($receipt->reference_no)])
            ->whereNull('excluded_at')->limit(2)->get();
        $row = $statements->count() === 1 ? $statements->first() : null;
        if ($row === null || $row->confirmed_at !== null || $row->match_status === 'matched'
            || $row->matched_payment_id || $row->move_id || $row->reconciled || ! filled($row->bank_account_ref)
            || $row->currency_code !== $receipt->currency_code || $row->transaction_date !== $receipt->received_on
            || BankIdentifiers::reference($row->reference_no) !== $receipt->reference_no
            || PaymentAmount::cents($row->amount) !== (int) $receipt->amount_cents
            || DB::table('bank_reconciliation_matches')->where('bank_statement_id', $row->id)->exists()
            || self::query($receipt->branch_id)->where('bank_statement_id', $row->id)->exists()) {
            return null;
        }

        return $row;
    }

    public function post(Request $request, int $branchId, int $id, int $actor, string $actorName, ?int $statementId): string
    {
        return DB::transaction(function () use ($request, $branchId, $id, $actor, $actorName, $statementId) {
            $branch = DB::table('branches')->where('id', $branchId)->lockForUpdate()->firstOrFail();
            $receipt = self::query($branchId)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($receipt->state === 'posted') {
                if (DB::table('other_revenue_corrections')->where('reversal_receipt_id', $id)->exists()) {
                    $this->reject('state', 'هذا السند معكوس محاسبياً ولا يمكن إعادة ترحيله.');
                }

                return $receipt->receipt_number;
            }
            if ($receipt->state !== 'draft') {
                $this->reject('state', 'لا يمكن ترحيل مسودة ملغاة.');
            }
            $category = OtherRevenueCategoryService::lookup((int) $receipt->category_id);
            if (! $category) {
                $this->reject('category_id', 'تعذر التحقق من تصنيف السند.');
            }
            if ($category->is_external && (int) $receipt->created_by === $actor) {
                $this->reject('approver', 'سند الطرف الخارجي يتطلب اعتماد مسؤول مالي غير مُعدّ المسودة.');
            }
            if ($category->is_external) {
                $this->assertEvidence(true, $receipt->document_reference, self::hasEvidence($id));
            }
            $this->assertCurrency($branch, $receipt->currency_code);
            if ($receipt->channel === 'bank') {
                $statement = $this->matchingStatement($receipt);
                if ($statement === null || $statementId !== (int) $statement->id) {
                    $this->reject('statement_id', 'يلزم بند كشف واحد غير مستخدم في نفس الفرع يطابق المرجع والمبلغ والتاريخ والعملة، دون تعارض مع سداد طلاب.');
                }
            } elseif ($statementId !== null) {
                $this->reject('statement_id', 'السند النقدي لا يرتبط ببند كشف بنكي.');
            }
            $journalCode = $receipt->channel === 'bank' ? 'BNK' : 'CSH';
            $liquidityCode = $receipt->channel === 'bank' ? '1020' : '1010';
            $amount = PaymentAmount::decimal((int) $receipt->amount_cents);
            $number = sprintf('OR-%04d-%08d', $branchId, $id);
            $this->journal->ensureBranchSetup($branchId, $receipt->currency_code);
            $this->assertAccounts($branchId, $journalCode, $liquidityCode, $receipt->currency_code);
            $move = $this->journal->postMove($branchId, $journalCode, 'entry', $receipt->received_on, $receipt->currency_code, [
                ['account_code' => $liquidityCode, 'debit' => $amount],
                ['account_code' => '4010', 'credit' => $amount],
            ], $number, 'other_revenue');
            $now = now();
            self::query($branchId)->where('id', $id)->update([
                'state' => 'posted', 'receipt_number' => $number, 'move_id' => $move,
                'posted_by' => $actor, 'posted_by_name' => $actorName, 'posted_at' => $now, 'bank_statement_id' => $statementId, 'updated_at' => $now,
            ]);
            if ($statementId !== null) {
                DB::table('bank_statements')->where('branch_id', $branchId)->where('id', $statementId)->update([
                    'match_status' => 'matched', 'reconciled' => true, 'move_id' => $move,
                    'confirmed_at' => $now, 'confirmed_by' => $actor, 'updated_at' => $now,
                ]);
            }
            AuditLogger::logAction($request, 'other_revenue_posted', 'other_revenue_receipt', $id, [
                'receipt_number' => $number, 'move_id' => $move, 'bank_statement_id' => $statementId,
                'amount' => $amount, 'currency_code' => $receipt->currency_code, 'receipt_attested' => true,
                'external_party' => (bool) $category->is_external, 'distinct_approver' => (int) $receipt->created_by !== $actor,
            ], $branchId);

            return $number;
        }, 3);
    }

    public function discard(Request $request, int $branch, int $id, int $actor, bool $canApprove, string $reason): void
    {
        DB::transaction(function () use ($request, $branch, $id, $actor, $canApprove, $reason) {
            DB::table('branches')->where('id', $branch)->lockForUpdate()->firstOrFail();
            $receipt = self::query($branch)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($canApprove || $actor === (int) $receipt->created_by, 403);
            if ($receipt->state === 'discarded') {
                return;
            }
            if ($receipt->state !== 'draft') {
                $this->reject('state', 'السند المرحّل لا يُعدّل ولا يُلغى من هنا. راجع الإدارة المالية.');
            }
            self::query($branch)->where('id', $id)->update([
                'state' => 'discarded', 'active_reference_key' => null, 'discard_reason' => $reason,
                'discarded_by' => $actor, 'discarded_at' => now(), 'updated_at' => now(),
            ]);
            AuditLogger::logAction($request, 'other_revenue_draft_discarded', 'other_revenue_receipt', $id, ['reason' => $reason], $branch);
        }, 3);
    }

    public static function hasEvidence(int $id): bool
    {
        return DB::table('other_revenue_evidence')->where('receipt_id', $id)->exists();
    }

    private function assertEvidence(bool $external, ?string $reference, bool $hasEvidence): void
    {
        if (! $external) {
            return;
        }
        $errors = [];
        if (! filled($reference)) {
            $errors['document_reference'] = 'أدخل مرجع العقد أو الفاتورة أو مستند الطرف الخارجي.';
        }
        if (! $hasEvidence) {
            $errors['evidence'] = 'أرفق نسخة من المستند المؤيد لهذا الإيراد.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertCurrency(object $branch, string $currency): void
    {
        if (! $branch->is_active || $branch->currency_code !== $currency) {
            $this->reject('currency_code', 'يلزم فرع نشط وعملة مطابقة لعملة حساباته. لا يدعم هذا السند تحويل العملات.');
        }
    }

    private function assertAccounts(int $branch, string $journalCode, string $liquidityCode, string $currency): void
    {
        $accounts = DB::table('account_accounts')->where('branch_id', $branch)->whereIn('code', [$liquidityCode, '4010'])->get()->keyBy('code');
        $journal = DB::table('account_journals')->where(['branch_id' => $branch, 'code' => $journalCode])->first();
        if ($accounts->get($liquidityCode)?->account_type !== 'asset_cash' || $accounts->get('4010')?->account_type !== 'income'
            || $journal?->currency_code !== $currency || $journal->type !== ($journalCode === 'BNK' ? 'bank' : 'cash')
            || (int) $journal->default_account_id !== (int) $accounts->get($liquidityCode)->id) {
            $this->reject('account', 'إعدادات دفتر القبض أو حساب الإيراد الآخر لا تطابق دليل حسابات الفرع. راجع الإدارة المالية.');
        }
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
