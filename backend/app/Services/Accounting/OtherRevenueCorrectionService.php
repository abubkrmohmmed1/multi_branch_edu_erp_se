<?php

namespace App\Services\Accounting;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OtherRevenueCorrectionService
{
    public const RECLASS = 'reclass';

    public const CASH_ERROR = 'cash_error';

    public function __construct(private readonly JournalPostingService $journal, private readonly PeriodLockService $periods) {}

    private static function query(?int $branch = null): Builder
    {
        return OtherRevenueService::query($branch)->join('other_revenue_corrections as c', 'c.receipt_id', '=', 'other_revenue_receipts.id');
    }

    public static function history(int $branch, int $id): Collection
    {
        return self::query($branch)->where('other_revenue_receipts.id', $id)->leftJoin('account_moves as reversal_move', 'reversal_move.id', '=', 'c.move_id')
            ->orderBy('c.id')->get(['c.*', 'reversal_move.name as move_name']);
    }

    public static function rollup(?int $branch, ?string $from, ?string $to): Collection
    {
        $receipts = OtherRevenueService::filterDates(OtherRevenueService::query($branch), $from, $to)
            ->where('state', 'posted')->selectRaw('currency_code, category_id, amount_cents AS gross_cents, 0 AS adjustment_cents, 1 AS receipt_count');
        $entries = self::query($branch)->when($from !== null, fn (Builder $q) => $q->where('c.effective_on', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('c.effective_on', '<=', $to));
        $receipts->unionAll((clone $entries)->selectRaw('currency_code, c.from_category_id AS category_id, 0 AS gross_cents, -CAST(c.amount_cents AS DECIMAL(18,0)) AS adjustment_cents, 0 AS receipt_count'))
            ->unionAll($entries->where('c.kind', self::RECLASS)->selectRaw('currency_code, c.to_category_id AS category_id, 0 AS gross_cents, c.amount_cents AS adjustment_cents, 0 AS receipt_count'));

        return DB::query()->fromSub($receipts, 'receipt_events')
            ->join('other_revenue_categories as categories', 'categories.id', '=', 'receipt_events.category_id')
            ->selectRaw('currency_code, category_id, categories.name as category_name, SUM(gross_cents + adjustment_cents) AS amount_cents, SUM(gross_cents) AS gross_cents, SUM(adjustment_cents) AS adjustment_cents, SUM(receipt_count) AS receipt_count')
            ->groupBy('currency_code', 'category_id', 'categories.name')->orderBy('currency_code')->orderBy('categories.name')->get();
    }

    public static function rules(): array
    {
        return [
            'kind' => ['required', 'in:'.self::RECLASS.','.self::CASH_ERROR],
            'to_category_id' => ['nullable', 'required_if:kind,'.self::RECLASS, 'prohibited_if:kind,'.self::CASH_ERROR, 'integer', 'min:1'],
            'effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_correction' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:255'],
            'request_key' => ['required', 'uuid'],
            'correct_without_refund' => ['required', 'accepted'],
        ];
    }

    public function correct(Request $request, int $branchId, int $id, int $actor, string $actorName, array $input): void
    {
        DB::transaction(function () use ($request, $branchId, $id, $actor, $actorName, $input) {
            $branch = DB::table('branches')->where('id', $branchId)->lockForUpdate()->firstOrFail();
            $receipt = OtherRevenueService::query($branchId)->where('id', $id)->lockForUpdate()->firstOrFail();
            $history = DB::table('other_revenue_corrections')->where('receipt_id', $id);
            $seen = (clone $history)->where('request_key', $input['request_key'])->first();
            $newCategory = isset($input['to_category_id']) ? (int) $input['to_category_id'] : null;
            if ($seen) {
                if ((int) $seen->approved_by !== $actor || $seen->kind !== $input['kind'] || $seen->effective_on !== $input['effective_on']
                    || $seen->reason !== $input['reason'] || ($seen->to_category_id === null ? null : (int) $seen->to_category_id) !== $newCategory) {
                    $this->reject('request_key', 'هذا الطلب استُخدم لتصحيح مختلف. أعد فتح السند قبل المتابعة.');
                }

                return;
            }
            $last = (clone $history)->orderByDesc('id')->first();
            if ((int) ($last->id ?? 0) !== (int) $input['expected_correction']) {
                $this->reject('expected_correction', 'تغيّر سجل التصحيح. راجع أحدث حالة للسند ثم أعد المحاولة.');
            }
            if (! $branch->is_active || $receipt->state !== 'posted' || $receipt->move_id === null || $last?->kind === self::CASH_ERROR) {
                $this->reject('kind', 'التصحيح متاح لسند مرحّل لم يسبق عكسه وفي فرع نشط.');
            }
            $date = $input['effective_on'];
            if ($date < ($last->effective_on ?? $receipt->received_on)) {
                $this->reject('effective_on', 'لا يسبق تاريخ التصحيح تاريخ القبض أو آخر تصحيح.');
            }
            $this->periods->assertPostingOpen($branchId, $date);
            $category = (int) ($last->to_category_id ?? $receipt->category_id);
            $isReclass = $input['kind'] === self::RECLASS;
            if ($isReclass && $newCategory === $category) {
                $this->reject('to_category_id', 'اختر تصنيفاً يختلف عن التصنيف الحالي.');
            }
            if ($isReclass) {
                $target = OtherRevenueCategoryService::lookup($newCategory);
                if (! $target?->is_active || $target->is_external) {
                    $this->reject('to_category_id', 'التصحيح متاح إلى تصنيف عادي نشط فقط. تصنيفات الطرف الخارجي تتطلب مسودة موثقة واعتماداً مستقلاً.');
                }
            }
            if (! $isReclass && ($receipt->channel !== 'cash' || $receipt->bank_statement_id !== null)) {
                $this->reject('kind', 'لا يُعكس السند المرتبط بكشف بنك من هذه الشاشة ولا يُعاد استخدام بند الكشف.');
            }
            if (! $isReclass && $receipt->currency_code !== $branch->currency_code) {
                $this->reject('currency_code', 'عملة السند لا تطابق عملة الفرع الحالية. راجع الإدارة المالية.');
            }

            $move = $isReclass ? null : $this->reverseCash($receipt, $date);
            $correctionId = DB::table('other_revenue_corrections')->insertGetId([
                'receipt_id' => $id, 'kind' => $input['kind'], 'effective_on' => $date, 'from_category_id' => $category,
                'to_category_id' => $newCategory, 'amount_cents' => $receipt->amount_cents, 'request_key' => $input['request_key'],
                'reason' => $input['reason'], 'approved_by' => $actor, 'approver_name' => $actorName, 'move_id' => $move,
                'reversal_receipt_id' => $isReclass ? null : $id, 'created_at' => now(),
            ]);
            AuditLogger::logAction($request, $isReclass ? 'other_revenue_reclassified' : 'other_revenue_cash_error_reversed', 'other_revenue_receipt', $id, [
                'correction_id' => $correctionId, 'effective_on' => $date, 'original_move_id' => $receipt->move_id,
                'correction_move_id' => $move, 'from_category_id' => $category, 'to_category_id' => $newCategory, 'no_refund_attested' => true,
            ], $branchId);
        }, 3);
    }

    private function reverseCash(object $receipt, string $date): int
    {
        $original = DB::table('account_moves as moves')->join('account_journals as journals', 'journals.id', '=', 'moves.journal_id')
            ->where('moves.id', $receipt->move_id)->where('moves.branch_id', $receipt->branch_id)->whereColumn('journals.branch_id', 'moves.branch_id')
            ->where('moves.state', 'posted')->where('moves.move_type', 'entry')->where('moves.partner_type', 'other_revenue')
            ->where('moves.date', $receipt->received_on)->where('moves.currency_code', $receipt->currency_code)->where('moves.ref', $receipt->receipt_number)
            ->where('journals.code', 'CSH')->where('journals.type', 'cash')->where('journals.currency_code', $receipt->currency_code)
            ->first(['moves.id', 'journals.default_account_id']);
        if (! $original || DB::table('account_moves')->where('reversed_entry_id', $receipt->move_id)->exists()) {
            $this->reject('account', 'القيد الأصلي غير صالح للعكس أو له قيد عكس سابق.');
        }
        $lines = DB::table('account_move_lines as lines')->join('account_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('lines.move_id', $receipt->move_id)->where('lines.branch_id', $receipt->branch_id)->whereColumn('accounts.branch_id', 'lines.branch_id')
            ->where('lines.currency_code', $receipt->currency_code)
            ->get(['lines.account_id', 'lines.debit', 'lines.credit', 'accounts.code', 'accounts.account_type']);
        $cash = $lines->firstWhere('code', '1010');
        $income = $lines->firstWhere('code', '4010');
        $cents = (int) $receipt->amount_cents;
        if ($lines->count() !== 2 || DB::table('account_move_lines')->where('move_id', $receipt->move_id)->count() !== 2
            || ! $cash || ! $income || $cash->account_type !== 'asset_cash' || $income->account_type !== 'income'
            || (int) $cash->account_id !== (int) $original->default_account_id
            || PaymentAmount::cents($cash->debit) !== $cents || PaymentAmount::cents($cash->credit) !== 0
            || PaymentAmount::cents($income->credit) !== $cents || PaymentAmount::cents($income->debit) !== 0) {
            $this->reject('account', 'بنود القيد الأصلي لا تطابق السند النقدي. راجع القيد قبل التصحيح.');
        }
        $amount = PaymentAmount::decimal($cents);

        return $this->journal->postMove((int) $receipt->branch_id, 'CSH', 'entry', $date, $receipt->currency_code, [
            ['account_id' => (int) $income->account_id, 'debit' => $amount],
            ['account_id' => (int) $cash->account_id, 'credit' => $amount],
        ], 'REV-'.$receipt->receipt_number, 'other_revenue', reversedEntryId: (int) $receipt->move_id);
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
