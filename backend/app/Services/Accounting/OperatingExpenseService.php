<?php

namespace App\Services\Accounting;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OperatingExpenseService
{
    public const DOCS = 'operating_expense_documents';

    public const PAY = 'operating_expense_disbursements';

    public const BANK = 'operating_bank_debits';

    public const FILES = 'operating_expense_evidence';

    public const VENDORS = 'operating_vendors';

    public const ITEMS = 'operating_expense_items';

    public function __construct(private readonly JournalPostingService $journal, private readonly PeriodLockService $periods) {}

    public static function documents(?int $branch): Builder
    {
        return DB::table(self::DOCS.' as d')->when($branch !== null, fn ($q) => $q->where('d.branch_id', $branch));
    }

    public static function docRules(bool $editing = false): array
    {
        return [
            'kind' => ['required', 'in:bill,voucher'], 'vendor_id' => ['required', 'integer', 'min:1'],
            'currency_code' => ['required', 'regex:/^[A-Z]{3}$/D'],
            'source_ref' => self::referenceRules(), 'category' => ['required', 'string', 'max:100'],
            'document_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'posting_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:document_on'],
            'due_on' => ['nullable', 'required_if:kind,bill', 'prohibited_if:kind,voucher', 'date_format:Y-m-d', 'after_or_equal:document_on'],
            'voucher_channel' => ['nullable', 'required_if:kind,voucher', 'prohibited_if:kind,bill', 'in:cash,bank'],
            'voucher_payment_ref' => ['nullable', 'required_if:kind,voucher', 'prohibited_if:kind,bill', 'string', 'max:80'],
            'ordinary_operating' => ['required', 'accepted'],
            'evidence' => self::evidenceRules(false),
            'items' => ['required', 'array', 'min:1', 'max:12'], 'items.*' => ['required', 'array:description,quantity,unit_amount'],
            'items.*.description' => ['required', 'string', 'max:160'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.unit_amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            $editing ? 'revision' : 'request_key' => $editing ? ['required', 'integer', 'min:1'] : ['required', 'uuid'],
        ];
    }

    public static function payRules(): array
    {
        return [
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()], 'channel' => ['required', 'in:cash,bank'],
            'recorded_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference_no' => self::referenceRules(), 'evidence' => self::evidenceRules(false),
            'request_key' => ['required', 'uuid'], 'paid_outside' => ['required', 'accepted'],
        ];
    }

    public static function bankRules(): array
    {
        return [
            'reference_no' => self::referenceRules(), 'bank_account_label' => ['required', 'string', 'max:100'],
            'currency_code' => ['required', 'regex:/^[A-Z]{3}$/D'], 'debited_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()], 'evidence' => self::evidenceRules(true),
            'debit_attested' => ['required', 'accepted'],
        ];
    }

    private static function referenceRules(): array
    {
        return ['required', 'string', 'max:80', 'regex:/\A[\p{L}\p{N}][\p{L}\p{N} ._\/-]*\z/u'];
    }

    private static function evidenceRules(bool $required): array
    {
        return [$required ? 'required' : 'nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:2048'];
    }

    public static function balances(int $id): array
    {
        $totals = DB::table(self::PAY)->where('document_id', $id)->whereIn('state', ['confirmed', 'pending'])
            ->selectRaw('state, SUM(amount_cents) as total')->groupBy('state')->pluck('total', 'state');

        return ['paid' => (int) ($totals['confirmed'] ?? 0), 'reserved' => (int) ($totals['pending'] ?? 0)];
    }

    public function addVendor(Request $request, int $branchId, string $name): void
    {
        $name = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $name) ?? '');
        if (! preg_match('/[\p{L}\p{N}]/u', $name)) {
            $this->fail('vendor_name', 'أدخل اسم المورد أو المستفيد.');
        }
        $key = mb_strtolower(BankIdentifiers::digits($name));
        $this->inBranch($branchId, function (object $branch) use ($request, $name, $key) {
            $this->currency($branch, $branch->currency_code);
            if (DB::table(self::VENDORS)->where(['branch_id' => $branch->id, 'name_key' => $key])->exists()) {
                $this->fail('vendor_name', 'المورد مسجل في هذا الفرع بالفعل.');
            }
            $id = DB::table(self::VENDORS)->insertGetId(['branch_id' => $branch->id, 'name' => $name, 'name_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($request, $branch->id, 'supplier_added', $id);
        });
    }

    public function saveDoc(Request $request, int $branchId, int $actor, array $input, ?int $id = null): int
    {
        $lines = array_map(fn ($item) => ['description' => $item['description'], 'quantity' => (int) $item['quantity'],
            'unit_cents' => PaymentAmount::cents($item['unit_amount'])], array_values($input['items']));
        $total = array_sum(array_map(fn ($item) => $item['quantity'] * $item['unit_cents'], $lines));
        if ($total > 999999999999) {
            $this->fail('items', 'إجمالي المستند يتجاوز الحد المسموح.');
        }
        $source = $this->reference($input['source_ref']);
        $row = [
            'branch_id' => $branchId, 'vendor_id' => (int) $input['vendor_id'], 'kind' => $input['kind'],
            'source_ref' => $source, 'active_source_key' => $this->key($source), 'category' => $input['category'],
            'document_on' => $input['document_on'], 'posting_on' => $input['posting_on'], 'due_on' => $input['due_on'] ?? null,
            'currency_code' => $input['currency_code'], 'total_cents' => $total,
            'voucher_channel' => $input['voucher_channel'] ?? null,
            'voucher_payment_ref' => isset($input['voucher_payment_ref']) ? $this->reference($input['voucher_payment_ref']) : null,
        ];
        $proof = $this->proof($input['evidence'] ?? null);

        return $this->inBranch($branchId, function (object $branch) use ($request, $row, $lines, $proof, $actor, $input, $id) {
            $doc = $id === null ? null : $this->document((int) $branch->id, $id);
            if ($doc === null) {
                $seen = DB::table(self::DOCS)->where(['branch_id' => $branch->id, 'created_by' => $actor, 'request_key' => $input['request_key']])->first();
                if ($seen) {
                    $same = $this->fieldsMatch($seen, $row) && $this->sameProof($seen->evidence_id, $proof)
                        && DB::table(self::ITEMS)->where('document_id', $seen->id)->orderBy('id')->get(['description', 'quantity', 'unit_cents'])
                            ->map(fn ($item) => ['description' => $item->description, 'quantity' => (int) $item->quantity, 'unit_cents' => (int) $item->unit_cents])->all() === $lines;
                    if (! $same) {
                        $this->fail('request_key', 'طلب الحفظ مستخدم لمستند أو بيانات مختلفة.');
                    }

                    return (int) $seen->id;
                }
            } else {
                if ($doc->kind !== $row['kind'] || $doc->state !== 'draft' || (int) $doc->revision !== (int) $input['revision']) {
                    $this->fail('revision', 'تغيّرت المسودة أو لم تعد قابلة للتعديل. أعد فتحها.');
                }
            }
            $this->currency($branch, $row['currency_code']);
            $this->periods->assertPostingOpen((int) $branch->id, $row['posting_on']);
            if (! DB::table(self::VENDORS)->where(['branch_id' => $branch->id, 'id' => $row['vendor_id']])->exists()) {
                $this->fail('vendor_id', 'اختر مورداً أو مستفيداً من الفرع الحالي.');
            }
            if (DB::table(self::DOCS)->where(['branch_id' => $branch->id, 'vendor_id' => $row['vendor_id'], 'active_source_key' => $row['active_source_key']])
                ->when($id !== null, fn ($query) => $query->where('id', '!=', $id))->exists()) {
                $this->fail('source_ref', 'مرجع المستند مسجل لنفس المورد في هذا الفرع. راجع الفاتورة أو السند الموجود.');
            }
            $evidence = $proof === null ? $doc?->evidence_id : $this->saveProof($proof);
            $row += ['evidence_id' => $evidence, 'updated_at' => now()];
            if ($doc === null) {
                $id = DB::table(self::DOCS)->insertGetId($row + ['created_by' => $actor, 'request_key' => $input['request_key'], 'created_at' => now()]);
            } else {
                DB::table(self::DOCS)->where('id', $id)->update($row + ['revision' => $doc->revision + 1]);
                DB::table(self::ITEMS)->where('document_id', $id)->delete();
                if ($proof !== null && $doc->evidence_id !== null) {
                    DB::table(self::FILES)->where('id', $doc->evidence_id)->delete();
                }
            }
            DB::table(self::ITEMS)->insert(array_map(fn ($item) => $item + ['document_id' => $id], $lines));
            $this->audit($request, $branch->id, $doc === null ? 'expense_drafted' : 'expense_draft_updated', $id, ['total_cents' => $row['total_cents']]);

            return $id;
        });
    }

    public function review(Request $request, int $branchId, int $id, int $actor, int $revision, string $action, ?string $reason): void
    {
        $this->inBranch($branchId, function (object $branch) use ($request, $id, $actor, $revision, $action, $reason) {
            $doc = $this->document((int) $branch->id, $id);
            if ($action === 'approve' && in_array($doc->state, ['posted', 'pending_bank'], true)) {
                return;
            }
            $transitions = ['submit' => 'draft', 'return' => 'submitted', 'approve' => 'submitted', 'discard' => 'draft'];
            if ($doc->state !== $transitions[$action] || (int) $doc->revision !== $revision) {
                $this->fail('revision', 'تغيّرت حالة المستند. أعد فتحه قبل اتخاذ الإجراء.');
            }
            $changes = ['revision' => $doc->revision + 1, 'updated_at' => now()];
            if ($action === 'submit') {
                if (! $doc->evidence_id) {
                    $this->fail('evidence', 'أرفق مستنداً مؤيداً قبل إرسال الفاتورة أو السند للمراجعة.');
                }
                $this->currency($branch, $doc->currency_code);
                $this->periods->assertPostingOpen((int) $branch->id, $doc->posting_on);
                $changes['state'] = 'submitted';
            } elseif ($action === 'return' || $action === 'discard') {
                $changes['state'] = $action === 'return' ? 'draft' : 'discarded';
                if ($action === 'discard') {
                    $changes['active_source_key'] = null;
                }
            } else {
                $this->currency($branch, $doc->currency_code);
                $this->periods->assertPostingOpen((int) $branch->id, $doc->posting_on);
                $changes += ['approved_by' => $actor, 'approved_at' => now()];
                if ($doc->kind === 'bill') {
                    $changes += ['state' => 'posted', 'move_id' => $this->postMove($doc, 'GEN', $doc->posting_on, '5200', '2100', $doc->total_cents, 'BILL-'.$id)];
                } else {
                    $bank = $doc->voucher_channel === 'bank';
                    $payId = $this->newPay($doc, (int) $doc->total_cents, $doc->voucher_channel, $doc->voucher_payment_ref, $doc->posting_on, $actor, (string) Str::uuid(), null);
                    $move = $bank ? null : $this->confirmPay($doc, DB::table(self::PAY)->find($payId), $actor, $doc->posting_on);
                    $changes += ['state' => $bank ? 'pending_bank' : 'posted', 'move_id' => $move];
                }
            }
            DB::table(self::DOCS)->where('id', $id)->update($changes);
            $this->audit($request, $branch->id, 'expense_'.$action, $id, ['state' => $changes['state'], 'reason' => $reason]);
        });
    }

    public function registerPay(Request $request, int $branchId, int $id, int $actor, array $input): void
    {
        $proof = $this->proof($input['evidence'] ?? null);
        $this->inBranch($branchId, function (object $branch) use ($request, $id, $actor, $input, $proof) {
            $doc = $this->document((int) $branch->id, $id);
            abort_unless($doc->kind === 'bill' && $doc->state === 'posted', 409);
            $reference = $this->reference($input['reference_no']);
            $amount = PaymentAmount::cents($input['amount']);
            $seen = DB::table(self::PAY)->where(['document_id' => $id, 'request_key' => $input['request_key']])->first();
            if ($seen) {
                if (! $this->fieldsMatch($seen, ['amount_cents' => $amount, 'reference_no' => $reference, 'channel' => $input['channel'], 'recorded_on' => $input['recorded_on']])
                    || ! $this->sameProof($seen->evidence_id, $proof)) {
                    $this->fail('request_key', 'طلب التسديد مستخدم لبيانات مختلفة.');
                }

                return;
            }
            $this->currency($branch, $doc->currency_code);
            $this->periods->assertPostingOpen((int) $branch->id, $input['recorded_on']);
            if ($input['recorded_on'] < $doc->posting_on) {
                $this->fail('recorded_on', 'تاريخ التسديد لا يسبق ترحيل الفاتورة.');
            }
            $balance = self::balances($id);
            if ($amount > (int) $doc->total_cents - $balance['paid'] - $balance['reserved']) {
                $this->fail('amount', 'المبلغ يتجاوز المتبقي المتاح بعد التسديدات المؤكدة والبنكية قيد المطابقة.');
            }
            $pay = $this->newPay($doc, $amount, $input['channel'], $reference, $input['recorded_on'], $actor, $input['request_key'], $proof);
            if ($input['channel'] === 'cash') {
                $this->confirmPay($doc, DB::table(self::PAY)->find($pay), $actor, $input['recorded_on']);
            }
            $this->audit($request, $branch->id, 'expense_payment_registered', $id, ['payment_id' => $pay, 'channel' => $input['channel'], 'amount_cents' => $amount]);
        });
    }

    public function addDebit(Request $request, int $branchId, int $actor, array $input): void
    {
        $proof = $this->proof($input['evidence']);
        $this->inBranch($branchId, function (object $branch) use ($request, $actor, $input, $proof) {
            $this->currency($branch, $input['currency_code']);
            $this->periods->assertPostingOpen((int) $branch->id, $input['debited_on']);
            $ref = $this->reference($input['reference_no']);
            $row = ['branch_id' => $branch->id, 'reference_no' => $ref, 'reference_key' => $this->key($ref), 'bank_account_label' => $input['bank_account_label'],
                'debited_on' => $input['debited_on'], 'currency_code' => $input['currency_code'], 'amount_cents' => PaymentAmount::cents($input['amount'])];
            $seen = DB::table(self::BANK)->where(['branch_id' => $branch->id, 'reference_key' => $row['reference_key']])->whereNull('discarded_at')->first();
            if ($seen) {
                if (! $this->fieldsMatch($seen, $row) || ! $this->sameProof($seen->evidence_id, $proof)) {
                    $this->fail('reference_no', 'يوجد بند صرف بنكي بنفس المرجع. راجعه قبل إعادة الإدخال.');
                }

                return;
            }
            $id = DB::table(self::BANK)->insertGetId($row + ['created_by' => $actor, 'evidence_id' => $this->saveProof($proof), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($request, $branch->id, 'expense_bank_debit_recorded', $id);
        });
    }

    public function discardDebit(Request $request, int $branchId, int $id, string $reason): void
    {
        $this->inBranch($branchId, function (object $branch) use ($request, $id, $reason) {
            $debit = DB::table(self::BANK)->where(['branch_id' => $branch->id, 'id' => $id])->lockForUpdate()->firstOrFail();
            if ($debit->discarded_at !== null || DB::table(self::PAY)->where('bank_debit_id', $id)->exists()) {
                $this->fail('reference_no', 'لا يمكن استبعاد بند مستخدم أو سبق استبعاده.');
            }
            DB::table(self::BANK)->where('id', $id)->update(['discarded_at' => now(), 'reference_key' => null, 'updated_at' => now()]);
            $this->audit($request, $branch->id, 'expense_bank_debit_discarded', $id, ['reason' => $reason]);
        });
    }

    public static function candidate(object $pay): ?object
    {
        if ($pay->state !== 'pending' || $pay->channel !== 'bank') {
            return null;
        }
        $debits = DB::table(self::BANK)->where(['branch_id' => $pay->branch_id, 'reference_key' => $pay->active_ref_key])
            ->whereNull('discarded_at')->limit(2)->get();
        $debit = $debits->count() === 1 ? $debits->first() : null;
        if (! $debit || $debit->currency_code !== $pay->currency_code || (int) $debit->amount_cents !== (int) $pay->amount_cents
            || $debit->reference_no !== $pay->reference_no || $debit->debited_on < $pay->recorded_on
            || DB::table(self::PAY)->where('bank_debit_id', $debit->id)->exists()) {
            return null;
        }

        return $debit;
    }

    public function bankAction(Request $request, int $branchId, int $docId, int $payId, int $actor, ?int $debit, ?string $discardReason): void
    {
        $this->inBranch($branchId, function (object $branch) use ($request, $docId, $payId, $actor, $debit, $discardReason) {
            $doc = $this->document((int) $branch->id, $docId);
            $pay = DB::table(self::PAY)->where(['id' => $payId, 'branch_id' => $branch->id, 'document_id' => $docId, 'channel' => 'bank'])->lockForUpdate()->firstOrFail();
            if ($pay->state === 'confirmed' && (int) $pay->bank_debit_id === $debit) {
                return;
            }
            if ($pay->state !== 'pending' || ! in_array($doc->state, ['posted', 'pending_bank'], true)) {
                $this->fail('payment', 'هذا التسديد ليس بانتظار المطابقة.');
            }
            if ($discardReason !== null) {
                DB::table(self::PAY)->where('id', $payId)->update(['state' => 'discarded', 'active_ref_key' => null, 'updated_at' => now()]);
                if ($doc->kind === 'voucher') {
                    DB::table(self::DOCS)->where('id', $docId)->update(['state' => 'draft',
                        'revision' => $doc->revision + 1, 'approved_by' => null, 'approved_at' => null, 'updated_at' => now()]);
                }
                $this->audit($request, $branch->id, 'expense_bank_payment_discarded', $docId, ['payment_id' => $payId, 'reason' => $discardReason]);

                return;
            }
            $this->currency($branch, $doc->currency_code);
            $statement = self::candidate($pay);
            if (! $statement || (int) $statement->id !== $debit) {
                $this->fail('debit_id', 'يلزم بند خصم واحد غير مستخدم يطابق مرجع التحويل والمبلغ والعملة والفرع، في تاريخ التحويل أو بعده.');
            }
            $move = $this->confirmPay($doc, $pay, $actor, $statement->debited_on, $debit);
            if ($doc->kind === 'voucher') {
                DB::table(self::DOCS)->where('id', $docId)->update(['state' => 'posted', 'move_id' => $move, 'updated_at' => now()]);
            }
            $this->audit($request, $branch->id, 'expense_bank_payment_confirmed', $docId, ['payment_id' => $payId, 'statement_id' => $debit, 'move_id' => $move]);
        });
    }

    public function reverseBill(Request $request, int $branchId, int $id, string $date, string $reason): void
    {
        $this->inBranch($branchId, function (object $branch) use ($request, $id, $date, $reason) {
            $doc = $this->document((int) $branch->id, $id);
            $balances = self::balances($id);
            $this->currency($branch, $doc->currency_code);
            if ($doc->kind !== 'bill' || $doc->state !== 'posted' || ! $doc->move_id || $balances['paid'] !== 0 || $balances['reserved'] !== 0 || $date < $doc->posting_on) {
                $this->fail('reversal_on', 'يمكن عكس فاتورة مرحّلة غير مسددة فقط، بعد تاريخ قيدها ودون تسديد قيد المطابقة.');
            }
            $original = DB::table('account_moves')->where(['id' => $doc->move_id, 'branch_id' => $branch->id, 'state' => 'posted',
                'currency_code' => $doc->currency_code, 'ref' => 'BILL-'.$id, 'partner_type' => 'expense_vendor', 'partner_id' => $doc->vendor_id])->first();
            $lines = DB::table('account_move_lines as l')->join('account_accounts as a', 'a.id', '=', 'l.account_id')
                ->where('l.move_id', $doc->move_id)->where('l.branch_id', $branch->id)->whereColumn('a.branch_id', 'l.branch_id')
                ->where('l.currency_code', $doc->currency_code)->get(['a.code', 'l.debit', 'l.credit'])->keyBy('code');
            if (! $original || $lines->count() !== 2 || DB::table('account_move_lines')->where('move_id', $doc->move_id)->count() !== 2
                || PaymentAmount::cents($lines->get('5200')?->debit) !== (int) $doc->total_cents || PaymentAmount::cents($lines->get('2100')?->credit) !== (int) $doc->total_cents
                || PaymentAmount::cents($lines->get('5200')?->credit) !== 0 || PaymentAmount::cents($lines->get('2100')?->debit) !== 0
                || DB::table('account_moves')->where('reversed_entry_id', $doc->move_id)->exists()) {
                $this->fail('reversal_on', 'القيد الأصلي لا يطابق الفاتورة أو له قيد عكسي سابق.');
            }
            $move = $this->postMove($doc, 'GEN', $date, '2100', '5200', (int) $doc->total_cents, 'REV-BILL-'.$id, (int) $doc->move_id);
            DB::table(self::DOCS)->where('id', $id)->update(['state' => 'reversed', 'reversal_move_id' => $move, 'reversed_on' => $date, 'reversal_reason' => $reason, 'updated_at' => now()]);
            $this->audit($request, $branch->id, 'expense_bill_reversed', $id, ['reason' => $reason, 'move_id' => $move]);
        });
    }

    private function newPay(object $doc, int $amount, string $channel, string $reference, string $date, int $actor, string $key, ?array $proof): int
    {
        $refKey = $this->key($reference);
        if (DB::table(self::PAY)->where(['branch_id' => $doc->branch_id, 'channel' => $channel, 'active_ref_key' => $refKey])->exists()) {
            $this->fail('reference_no', 'مرجع الصرف مسجل لسند أو تسديد في هذا الفرع بالفعل.');
        }

        return DB::table(self::PAY)->insertGetId(['document_id' => $doc->id, 'branch_id' => $doc->branch_id, 'amount_cents' => $amount,
            'currency_code' => $doc->currency_code, 'channel' => $channel, 'recorded_on' => $date, 'reference_no' => $reference,
            'active_ref_key' => $refKey, 'state' => 'pending', 'request_key' => $key, 'recorded_by' => $actor,
            'evidence_id' => $proof === null ? null : $this->saveProof($proof), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function confirmPay(object $doc, object $pay, int $actor, string $date, ?int $debit = null): int
    {
        $cash = $pay->channel === 'cash';
        $move = $this->postMove($doc, $cash ? 'CSH' : 'BNK', $date, $doc->kind === 'bill' ? '2100' : '5200',
            $cash ? '1010' : '1020', (int) $pay->amount_cents, 'EXP-PAY-'.$pay->id);
        DB::table(self::PAY)->where('id', $pay->id)->update(['confirmed_on' => $date, 'state' => 'confirmed', 'move_id' => $move,
            'bank_debit_id' => $debit, 'confirmed_by' => $actor, 'updated_at' => now()]);

        return $move;
    }

    private function postMove(object $doc, string $journal, string $date, string $debit, string $credit, int $cents, string $reference, ?int $reverses = null): int
    {
        $branch = (int) $doc->branch_id;
        $this->periods->assertPostingOpen($branch, $date);
        $this->journal->ensureBranchSetup($branch, $doc->currency_code);
        if (! DB::table('account_accounts')->where(['branch_id' => $branch, 'code' => '5200'])->exists()) {
            DB::table('account_accounts')->insert(['branch_id' => $branch, 'code' => '5200', 'name' => 'General Operating Expense',
                'account_type' => 'expense', 'reconcile' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        $checks = ['5200' => 'expense', '2100' => 'liability_payable', '1010' => 'asset_cash', '1020' => 'asset_cash'];
        foreach ([$debit, $credit] as $code) {
            if (! DB::table('account_accounts')->where(['branch_id' => $branch, 'code' => $code, 'account_type' => $checks[$code]])->exists()) {
                $this->fail('account', 'دليل الحسابات لا يطابق القيد المطلوب.');
            }
        }
        if (! DB::table('account_journals')->where(['branch_id' => $branch, 'code' => $journal, 'currency_code' => $doc->currency_code])->exists()) {
            $this->fail('account', 'عملة الدفتر لا تطابق عملة المستند.');
        }
        $amount = PaymentAmount::decimal($cents);

        return $this->journal->postMove($branch, $journal, 'entry', $date, $doc->currency_code, [
            ['account_code' => $debit, 'debit' => $amount], ['account_code' => $credit, 'credit' => $amount],
        ], $reference, 'expense_vendor', (int) $doc->vendor_id, $reverses);
    }

    private function inBranch(int $id, \Closure $operation): mixed
    {
        return DB::transaction(fn () => $operation(DB::table('branches')->where('id', $id)->lockForUpdate()->firstOrFail()), 3);
    }

    private function document(int $branch, int $id): object
    {
        return DB::table(self::DOCS)->where(['branch_id' => $branch, 'id' => $id])->lockForUpdate()->firstOrFail();
    }

    private function currency(object $branch, string $code): void
    {
        if (! $branch->is_active || $branch->currency_code !== $code) {
            $this->fail('currency_code', 'يلزم فرع نشط وعملة مطابقة لعملة الفرع.');
        }
    }

    private function fieldsMatch(object $row, array $expected): bool
    {
        foreach ($expected as $field => $value) {
            if ((string) $row->$field !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    private function reference(string $value): string
    {
        $ref = BankIdentifiers::reference($value);
        if (! preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} ._\/-]*\z/u', $ref)) {
            $this->fail('reference_no', 'أدخل مرجعاً واضحاً للمستند أو الصرف.');
        }

        return $ref;
    }

    private function key(string $reference): string
    {
        return mb_strtoupper(BankIdentifiers::reference($reference));
    }

    private function proof(?UploadedFile $file): ?array
    {
        return $file ? ['mime_type' => $file->getMimeType(), 'content_base64' => base64_encode($file->getContent())] : null;
    }

    private function saveProof(array $proof): int
    {
        return DB::table(self::FILES)->insertGetId($proof);
    }

    private function sameProof(?int $id, ?array $proof): bool
    {
        return ($id === null ? null : (array) DB::table(self::FILES)->where('id', $id)->first(['mime_type', 'content_base64'])) === $proof;
    }

    private function audit(Request $request, int $branch, string $action, int $id, array $data = []): void
    {
        AuditLogger::logAction($request, $action, 'operating_expense', $id, $data, $branch);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
