<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PeriodLockService
{
    public function assertPostingOpen(int $branch, string $date): void
    {
        $lockedThrough = DB::table('financial_period_locks')->where('branch_id', $branch)->max('locked_through');
        if ($lockedThrough !== null && $date <= $lockedThrough) {
            throw ValidationException::withMessages(['posting_date' => "الفترة مقفلة حتى {$lockedThrough} لهذا الفرع. استخدم فترة مفتوحة."]);
        }
    }

    public function lock(int $branch, string $date, int $approver, string $reason): array
    {
        return DB::transaction(function () use ($branch, $date, $approver, $reason) {
            DB::table('branches')->where('id', $branch)->lockForUpdate()->first();
            $this->assertPostingOpen($branch, $date);
            $pending = DB::table('bank_statements')->where('branch_id', $branch)
                ->whereDate('transaction_date', '<=', $date)->whereNull('excluded_at')
                ->whereNotNull('currency_code')->whereNull('confirmed_at')->count();
            $pending += DB::table('pending_bank_payments')->where('branch_id', $branch)
                ->whereDate('created_at', '<=', $date)->whereNull('payment_id')->whereNull('cancelled_at')->count();
            $pending += DB::table('payment_notices')->where('branch_id', $branch)
                ->whereDate('created_at', '<=', $date)->where('status', 'pending')->count();
            $pending += BankPaymentService::unlinkedManualNotices()->where('notices.branch_id', $branch)
                ->whereDate('notices.reviewed_at', '<=', $date)->count();
            if (Schema::hasTable('other_revenue_receipts')) {
                $pending += DB::table('other_revenue_receipts')->where('branch_id', $branch)
                    ->where('received_on', '<=', $date)->where('state', 'draft')->count();
            }
            if ($pending > 0) {
                throw ValidationException::withMessages(['locked_through' => 'توجد مطابقة أو دفعات أو سندات إيراد معلّقة قبل نهاية الفترة. راجعها قبل القفل.']);
            }

            $row = ['branch_id' => $branch, 'locked_through' => $date, 'approved_by' => $approver, 'reason' => $reason, 'created_at' => now()];
            $id = DB::table('financial_period_locks')->insertGetId($row);
            DB::table('audit_logs')->insert([
                'branch_id' => $branch, 'user_id' => $approver, 'action' => 'financial_period_locked',
                'entity_type' => 'financial_period_lock', 'entity_id' => $id,
                'payload' => json_encode(['locked_through' => $date, 'reason' => $reason, 'review_attested' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return ['id' => $id] + $row;
        }, 3);
    }
}
