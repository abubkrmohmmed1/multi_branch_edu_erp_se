<?php

namespace App\Services\Accounting;

use App\Services\InvoicePrintMetadata;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InvoiceRegister
{
    public const STATES = ['draft', 'unpaid', 'partial', 'paid', 'cancel'];

    public static function query(?int $branch, array $gradeNames = []): Builder
    {
        return DB::table('invoices')
            ->join('students', 'invoices.student_id', '=', 'students.id')
            ->join('branches', 'invoices.branch_id', '=', 'branches.id')
            ->when($branch !== null, fn ($q) => $q->where('invoices.branch_id', $branch))
            // نطاق المحاسب: صفوف محددة بس، والفاضي معناه الفرع بالكامل.
            ->when($gradeNames !== [], fn ($q) => $q->whereIn('students.grade_level', $gradeNames))
            ->select('invoices.*', 'students.full_name as student_name', 'students.academic_code', 'branches.name as branch_name');
    }

    public static function filter(Builder $query, ?int $branch, string $term, string $state): Builder
    {
        if ($term !== '') {
            $term = preg_replace('/\s+/u', ' ', $term);
            $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));
            $numberPrefix = $like.'%';
            $namePattern = '%'.$like.'%';
            $sqlite = DB::connection()->getDriverName() === 'sqlite';
            // These are fixed SQL identifiers, not user-provided columns.
            $prefix = static fn (string $column): string => ($sqlite ? $column : "LOWER({$column})")." LIKE ? ESCAPE '!'";
            $ids = static fn (): Builder => DB::table('invoices')->select('id')
                ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch));
            // Scope is enforced by the outer register query. Keeping the prefix lookup branch-free
            // lets SQLite seek its narrow number index instead of scanning a branch's invoices.
            $byNumber = DB::table('invoices')->select('id')->whereRaw($prefix('invoice_number'), [$numberPrefix]);
            $byCode = DB::table('students')->select('id')->whereRaw($prefix('academic_code'), [$numberPrefix]);
            if (preg_match('/\A(?:INV|EXF)-/i', $term)) {
                // A recognizable invoice prefix needs no student-name scan.
                if (strtoupper($term) === 'INV-') {
                    // The common broad prefix matches most school invoices. Walk the ordered page
                    // rather than materializing hundreds of thousands of matching identifiers.
                    $query->whereRaw("UPPER(SUBSTR(invoices.invoice_number, 1, 4)) = ?", ['INV-']);
                } else {
                    $query->whereIn('invoices.id', $byNumber);
                }
            } else {
                if (! preg_match('/\ASTU-/i', $term)) {
                    // Contains search in the smaller student directory preserves Arabic surname lookup.
                    $byCode->unionAll(DB::table('students')->select('id')->whereRaw($prefix('full_name'), [$namePattern]));
                }
                $byStudent = $ids()->whereIn('student_id', $byCode);
                $query->whereIn('invoices.id', preg_match('/\ASTU-/i', $term) ? $byStudent : $byNumber->unionAll($byStudent));
            }
        }
        if (in_array($state, ['draft', 'cancel'], true)) {
            $query->where('invoices.state', $state);
        } elseif (in_array($state, self::STATES, true)) {
            $query->where(fn ($q) => $q->whereNull('invoices.state')->orWhereNotIn('invoices.state', ['draft', 'cancel']))
                ->where('invoices.status', $state);
        }

        return $query;
    }

    public static function cursorPage(Builder $query, int $size, string $key, ?string $raw): CursorPaginator
    {
        $cursor = null;
        if ($raw !== null) {
            $payload = json_decode(base64_decode(strtr($raw, '-_', '+/'), true) ?: '', true);
            if (! is_array($payload) || ! is_int($payload['register_id'] ?? null) || $payload['register_id'] < 1
                || ! is_bool($payload['_pointsToNextItems'] ?? null)) {
                throw ValidationException::withMessages([$key => 'رابط صفحة النتائج غير صالح. أعد البحث من الصفحة الأولى.']);
            }
            $cursor = new Cursor(['register_id' => $payload['register_id']], $payload['_pointsToNextItems']);
        }

        return $query->addSelect('invoices.id as register_id')->orderByDesc('register_id')->cursorPaginate($size, ['*'], $key, $cursor);
    }

    public static function state(object $invoice): string
    {
        return in_array($invoice->state, ['draft', 'cancel'], true) ? $invoice->state : $invoice->status;
    }

    public static function detail(object $invoice, string $role, array $permissions, bool $selectedBranch): object
    {
        $invoice = InvoicePrintMetadata::attach(collect([$invoice]))->first();
        $branch = (int) $invoice->branch_id;
        $invoice->display_state = self::state($invoice);
        $invoice->remaining = PaymentAmount::decimal(max(0, (PaymentAmount::cents($invoice->net_amount) ?? 0) - (PaymentAmount::cents($invoice->paid_amount) ?? 0)));
        $invoice->receipts = DB::table('payments')->where(['branch_id' => $branch, 'invoice_id' => $invoice->id])
            ->orderByDesc('id')->get(['receipt_number', 'amount', 'applied_amount', 'payment_channel', 'paid_at']);
        $invoice->payment_reviews_pending = DB::table('pending_bank_payments')->where(['branch_id' => $branch, 'invoice_id' => $invoice->id])
            ->whereNull('payment_id')->whereNull('cancelled_at')->count()
            + DB::table('payment_notices')->where(['branch_id' => $branch, 'invoice_id' => $invoice->id, 'status' => 'pending'])->count();
        $lock = DB::table('financial_period_locks')->where('branch_id', $branch)->max('locked_through');
        $invoice->locked_through = $lock && now()->toDateString() <= $lock ? $lock : null;
        $write = $selectedBranch && ($role === 'super_admin' || in_array('invoices.manage', $permissions, true));
        $approve = $write && in_array($role, ['finance_manager', 'super_admin'], true);
        $posting = $write && $invoice->locked_through === null;
        $annual = $invoice->billing_kind === 'standard';
        $draft = $invoice->state === 'draft';
        $posted = $invoice->state === 'posted' && $invoice->move_id !== null;
        $duplicateReview = false;
        if ($annual) {
            $tuple = ['branch_id' => $branch, 'student_id' => $invoice->student_id, 'academic_year' => $invoice->academic_year];
            $selected = DB::table('annual_invoice_slots')->where($tuple)->value('invoice_id');
            $duplicateReview = $selected !== null ? (int) $selected !== (int) $invoice->id
                : DB::table('invoices')->where($tuple)->where('billing_kind', 'standard')->count() > 1;
        }
        $invoice->branch_required = ! $selectedBranch;
        $invoice->duplicate_review = $duplicateReview;
        $invoice->actions = [
            'draft' => $write && $annual && $draft && ! $duplicateReview,
            'post' => $posting && $annual && $draft && ! $duplicateReview,
            'append' => $posting && $approve && $annual && $posted && ! $duplicateReview,
            'credit' => $posting && $approve && $posted,
            'payment' => $posting && BankPaymentService::isOpen($invoice) && ! $duplicateReview,
            'notice' => $selectedBranch && in_array('notices.submit', $permissions, true) && BankPaymentService::isOpen($invoice) && ! $duplicateReview,
        ];

        return $invoice;
    }
}
