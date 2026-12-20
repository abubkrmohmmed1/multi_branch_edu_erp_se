<?php

namespace Tests\Feature;

use App\Services\Accounting\OperatingExpenseService as Expenses;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OperatingExpensesTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/admin/finance/expenses';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 30));
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $this->post(self::PAGE.'/vendors', ['branch_id' => 1, 'vendor_name' => 'مورد الصيانة التجريبي'])->assertRedirect(self::PAGE);
    }

    private function signIn(string $role, ?int $branch = null): int
    {
        $id = (int) DB::table('users')->where('email', "$role@madar.edu")->value('id');
        $this->withSession(['admin_user_id' => $id, 'admin_branch_id' => $branch]);

        return $id;
    }

    private function apiAs(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => "$role@madar.edu", 'password' => 'password123'])->assertOk()->json('token'));
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('synthetic-proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aU9sAAAAASUVORK5CYII='));
    }

    private function bill(array $changes = []): array
    {
        return array_replace(['kind' => 'bill', 'branch_id' => 1, 'vendor_id' => 1, 'source_ref' => 'INV-SUP-001', 'category' => 'صيانة',
            'document_on' => '2026-12-16', 'posting_on' => '2026-12-16', 'due_on' => '2026-12-19', 'currency_code' => 'SDG',
            'evidence' => $this->proof(), 'ordinary_operating' => 1, 'request_key' => (string) Str::uuid(),
            'items' => [['description' => 'صيانة قاعة', 'quantity' => 2, 'unit_amount' => '100.07'], ['description' => 'مستلزمات', 'quantity' => 1, 'unit_amount' => '40.16']]], $changes);
    }

    private function pay(array $changes = []): array
    {
        return array_replace(['amount' => '40.15', 'channel' => 'cash', 'recorded_on' => '2026-12-19', 'reference_no' => 'CASH-QA-001',
            'paid_outside' => 1, 'request_key' => (string) Str::uuid()], $changes);
    }

    private function bank(array $changes = []): array
    {
        return array_replace(['branch_id' => 1, 'currency_code' => 'SDG', 'reference_no' => 'OUT-QA-001', 'bank_account_label' => 'بنك المثال 4810',
            'debited_on' => '2026-12-20', 'amount' => '100.05', 'evidence' => $this->proof(), 'debit_attested' => 1], $changes);
    }

    private function voucher(array $changes = []): array
    {
        return $this->bill(array_replace(['kind' => 'voucher', 'source_ref' => 'EXP-001', 'due_on' => null, 'posting_on' => '2026-12-19',
            'voucher_channel' => 'cash', 'voucher_payment_ref' => 'CASH-QA-001'], $changes));
    }

    private function create(array $input): int
    {
        $this->post(self::PAGE, $input)->assertRedirect();
        $id = (int) DB::table(Expenses::DOCS)->where('request_key', $input['request_key'])->value('id');
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function step(int $id, string $action, array $extra = [])
    {
        return $this->post(self::PAGE."/{$id}/{$action}", $extra + ['revision' => DB::table(Expenses::DOCS)->where('id', $id)->value('revision')]);
    }

    private function postedBill(): int
    {
        $id = $this->create($this->bill());
        $this->step($id, 'submit')->assertRedirect(self::PAGE.'/'.$id);
        $this->signIn('finance', 1);
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect(self::PAGE.'/'.$id);

        return $id;
    }

    private function ledger(int $move, string $code, string $debit, string $credit): void
    {
        $this->assertDatabaseHas('account_move_lines', ['move_id' => $move, 'branch_id' => 1,
            'account_id' => DB::table('account_accounts')->where(['branch_id' => 1, 'code' => $code])->value('id'), 'debit' => $debit, 'credit' => $credit]);
    }

    public function test_bill_is_editable_only_before_review_and_posts_payable_not_payment(): void
    {
        $this->get(self::PAGE)->assertOk()->assertSee('الموردون والمنصرفات');
        $this->get(self::PAGE.'/new?kind=bill')->assertOk()->assertSee('تاريخ الاستحقاق');
        $form = $this->bill();
        $id = $this->create($form);
        $url = self::PAGE.'/'.$id;
        $this->post(self::PAGE, $form)->assertRedirect($url);
        $this->post(self::PAGE, array_replace($form, ['category' => 'مصاريف أخرى']))->assertSessionHasErrors('request_key');
        $this->post(self::PAGE, $this->bill(['source_ref' => 'inv-sup-٠٠١']))->assertSessionHasErrors('source_ref');
        $this->assertDatabaseCount('account_moves', 0);
        $this->get($url.'/edit')->assertOk()->assertSee('صيانة قاعة');
        $this->get($url.'/evidence')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $edited = $this->bill(['revision' => 1, 'category' => 'صيانة وتشغيل', 'evidence' => null]);
        $this->post($url.'/edit', $edited)->assertRedirect($url);
        $this->post($url.'/edit', $edited)->assertSessionHasErrors('revision');
        $this->assertDatabaseCount(Expenses::ITEMS, 2);
        $this->step($id, 'submit')->assertRedirect($url);
        $this->step($id, 'approve', ['reviewed' => 1])->assertForbidden();
        $this->post($url.'/edit', $edited)->assertSessionHasErrors('revision');
        $this->signIn('finance', 1);
        $this->get($url)->assertOk()->assertSee('الاعتماد يثبت الدين للمورد');
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect($url);
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect($url);
        $this->assertDatabaseHas(Expenses::DOCS, ['id' => $id, 'state' => 'posted', 'total_cents' => 24030, 'move_id' => 1]);
        $this->ledger(1, '5200', '240.30', '0.00');
        $this->ledger(1, '2100', '0.00', '240.30');
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseCount(Expenses::PAY, 0);
        $this->get(self::PAGE.'?balance=overdue')->assertOk()->assertSee('INV-SUP-001')->assertSee('متأخرة')->assertSee('240.30');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('other_revenue_receipts', 0);
    }

    public function test_cash_and_matched_bank_settlement_affect_payable_once_without_changing_expense(): void
    {
        $id = $this->postedBill();
        $url = self::PAGE.'/'.$id;
        $cash = $this->pay();
        $this->post($url.'/pay', $cash)->assertRedirect($url);
        $this->post($url.'/pay', $cash)->assertRedirect($url);
        $this->post($url.'/pay', array_replace($cash, ['amount' => '40.16']))->assertSessionHasErrors('request_key');
        $this->ledger(2, '2100', '40.15', '0.00');
        $this->ledger(2, '1010', '0.00', '40.15');
        $bank = $this->pay(['amount' => '100.05', 'channel' => 'bank', 'reference_no' => 'OUT-QA-001']);
        $this->post($url.'/pay', $bank)->assertRedirect($url);
        $pending = DB::table(Expenses::PAY)->where('state', 'pending')->first();
        $this->assertDatabaseCount('account_moves', 2);
        $this->get($url)->assertOk()->assertSee('تسديد بنكي قيد المطابقة')->assertSee('200.15')->assertSee('100.05');
        $this->post($url.'/pay', $this->pay(['amount' => '100.11', 'reference_no' => 'OTHER-CASH']))->assertSessionHasErrors('amount');
        $this->post($url.'/bank-confirm', ['pay_id' => $pending->id, 'debit_id' => 1, 'confirm_review' => 1])->assertSessionHasErrors('debit_id');
        $this->post(self::PAGE.'/bank-debits', $this->bank(['amount' => '100.04']))->assertRedirect();
        $this->post($url.'/bank-confirm', ['pay_id' => $pending->id, 'debit_id' => 1, 'confirm_review' => 1])->assertSessionHasErrors('debit_id');
        $this->post(self::PAGE.'/bank-debits/1/discard', ['branch_id' => 1, 'reason' => 'بيانات إدخال غير صحيحة'])->assertRedirect();
        $this->post(self::PAGE.'/bank-debits', $this->bank())->assertRedirect();
        $this->post(self::PAGE.'/bank-debits', $this->bank())->assertRedirect();
        $this->assertDatabaseCount(Expenses::BANK, 2);
        $this->get($url)->assertOk()->assertSee('تأكيد مطابقة الصرف');
        $this->post($url.'/bank-confirm', ['pay_id' => $pending->id, 'debit_id' => 2, 'confirm_review' => 1])->assertRedirect($url);
        $this->post($url.'/bank-confirm', ['pay_id' => $pending->id, 'debit_id' => 2, 'confirm_review' => 1])->assertRedirect($url);
        $this->assertDatabaseCount('account_moves', 3);
        $this->ledger(3, '2100', '100.05', '0.00');
        $this->ledger(3, '1020', '0.00', '100.05');
        $this->assertDatabaseHas('account_moves', ['id' => 3, 'date' => '2026-12-20']);
        $this->post($url.'/pay', $this->pay(['amount' => '100.10', 'reference_no' => 'FINAL-CASH']))->assertRedirect($url);
        $this->assertSame(['paid' => 24030, 'reserved' => 0], Expenses::balances($id));
        $this->get(self::PAGE.'?balance=paid')->assertOk()->assertSee('مسدد');
        $this->get(self::PAGE.'?balance=overdue')->assertOk()->assertDontSee('INV-SUP-001');
        $this->assertDatabaseCount('bank_statements', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('account_moves', 4);
    }

    public function test_direct_cash_voucher_posts_without_payable_and_two_kinds_share_duplicate_checks(): void
    {
        $id = $this->postedBill();
        $this->post(self::PAGE, $this->voucher(['source_ref' => 'INV-SUP-001']))->assertSessionHasErrors('source_ref');
        $this->post(self::PAGE.'/'.$id.'/pay', $this->pay())->assertRedirect();
        $this->signIn('accountant');
        $voucher = $this->create($this->voucher());
        $this->step($voucher, 'submit')->assertRedirect();
        $this->signIn('finance', 1);
        $this->step($voucher, 'approve', ['reviewed' => 1])->assertSessionHasErrors('reference_no');
        $this->step($voucher, 'return', ['reason' => 'إصلاح المرجع'])->assertRedirect();
        $updated = $this->voucher(['voucher_payment_ref' => 'PAY-EXP-002', 'revision' => DB::table(Expenses::DOCS)->where('id', $voucher)->value('revision')]);
        $this->post(self::PAGE.'/'.$voucher.'/edit', $updated)->assertRedirect();
        $this->step($voucher, 'submit')->assertRedirect();
        $this->step($voucher, 'approve', ['reviewed' => 1])->assertRedirect();
        $this->assertDatabaseHas(Expenses::DOCS, ['id' => $voucher, 'state' => 'posted', 'move_id' => 3]);
        $this->ledger(3, '5200', '240.30', '0.00');
        $this->ledger(3, '1010', '0.00', '240.30');
        $this->post(self::PAGE.'/'.$id.'/pay', $this->pay(['reference_no' => 'pay-exp-٠٠٢']))->assertSessionHasErrors('reference_no');
        $this->assertDatabaseCount('account_moves', 3);
    }

    public function test_bank_voucher_waits_then_matches_without_duplicate_or_payable(): void
    {
        $id = $this->create($this->voucher(['voucher_channel' => 'bank', 'voucher_payment_ref' => 'OUT-QA-001']));
        $this->step($id, 'submit')->assertRedirect();
        $this->signIn('finance', 1);
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect();
        $this->assertDatabaseHas(Expenses::DOCS, ['id' => $id, 'state' => 'pending_bank', 'move_id' => null]);
        $this->assertDatabaseCount('account_moves', 0);
        $this->post(self::PAGE.'/bank-debits', $this->bank(['amount' => '240.30']))->assertRedirect();
        $pay = DB::table(Expenses::PAY)->where('document_id', $id)->value('id');
        $this->post(self::PAGE.'/'.$id.'/bank-confirm', ['pay_id' => $pay, 'debit_id' => 1, 'confirm_review' => 1])->assertRedirect();
        $this->assertDatabaseHas(Expenses::DOCS, ['id' => $id, 'state' => 'posted', 'move_id' => 1]);
        $this->ledger(1, '5200', '240.30', '0.00');
        $this->ledger(1, '1020', '0.00', '240.30');
        $this->post(self::PAGE.'/bank-debits/1/discard', ['branch_id' => 1, 'reason' => 'لا يمكن بعد التأكيد'])->assertSessionHasErrors('reference_no');
        $this->assertDatabaseCount('account_moves', 1);
    }

    public function test_ledger_lock_and_unpaid_bill_reversal_are_fail_closed(): void
    {
        $id = $this->postedBill();
        $this->apiAs('finance');
        $lock = ['branch_id' => 1, 'locked_through' => '2026-12-19', 'reason' => 'اختبار الفترة', 'reconciliations_reviewed' => true];
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertCreated();
        $this->post(self::PAGE.'/'.$id.'/pay', $this->pay())->assertSessionHasErrors('posting_date');
        $original = DB::table('account_moves')->first();
        $reverse = ['reversal_on' => '2026-12-19', 'reason' => 'فاتورة سجلت بالخطأ', 'no_refund' => 1];
        $this->post(self::PAGE.'/'.$id.'/reverse', $reverse)->assertSessionHasErrors('posting_date');
        $this->post(self::PAGE.'/'.$id.'/reverse', array_replace($reverse, ['reversal_on' => '2026-12-20']))->assertRedirect();
        $this->assertEquals($original, DB::table('account_moves')->find(1));
        $this->assertDatabaseHas('account_moves', ['id' => 2, 'reversed_entry_id' => 1]);
        $this->ledger(2, '2100', '240.30', '0.00');
        $this->ledger(2, '5200', '0.00', '240.30');
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('معكوسة محاسبياً');
    }

    public function test_branch_roles_private_evidence_and_pending_prevent_unsafe_period_close(): void
    {
        $this->signIn('finance', 4);
        $this->post(self::PAGE.'/vendors', ['branch_id' => 4, 'vendor_name' => 'مورد مستقل الرياض'])->assertRedirect();
        $id = $this->create($this->bill(['branch_id' => 4, 'currency_code' => 'SAR', 'vendor_id' => 2]));
        $this->step($id, 'submit')->assertRedirect();
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect();
        $this->signIn('accountant');
        $this->get(self::PAGE.'/'.$id)->assertNotFound();
        $this->get(self::PAGE.'/'.$id.'/evidence')->assertNotFound();
        $this->get(self::PAGE.'?branch_id=4')->assertOk()->assertDontSee('مورد مستقل الرياض');
        $this->get(self::PAGE.'/bank-debits')->assertForbidden();
        $this->post(self::PAGE, $this->bill(['vendor_id' => 2]))->assertSessionHasErrors('vendor_id');
        $this->post(self::PAGE, $this->bill(['currency_code' => 'SAR']))->assertSessionHasErrors('currency_code');
        $bill = $this->postedBill();
        $this->post(self::PAGE.'/'.$bill.'/pay', $this->pay(['channel' => 'bank']))->assertRedirect();
        $pay = DB::table(Expenses::PAY)->where('document_id', $bill)->value('id');
        $this->apiAs('finance');
        $lock = ['branch_id' => 1, 'locked_through' => '2026-12-19', 'reason' => 'اختبار القفل', 'reconciliations_reviewed' => true];
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertUnprocessable();
        $this->post(self::PAGE.'/'.$bill.'/bank-discard', ['pay_id' => $pay, 'reason' => 'إدخال مكرر', 'confirm_review' => 1])->assertRedirect();
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertCreated();
        $this->signIn('finance');
        $this->get(self::PAGE)->assertOk()->assertSee('SAR')->assertSee('SDG');
        $this->post(self::PAGE.'/'.$bill.'/pay', $this->pay())->assertForbidden();
        $this->signIn('teacher');
        $this->get(self::PAGE)->assertForbidden();
        $this->apiAs('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertDontSee('INV-SUP-001');
    }

    public function test_cancelled_bank_voucher_can_be_reviewed_again_without_reusing_the_first_payment_id(): void
    {
        $id = $this->create($this->voucher(['voucher_channel' => 'bank', 'voucher_payment_ref' => 'OUT-QA-001']));
        $originalKey = DB::table(Expenses::DOCS)->where('id', $id)->value('request_key');
        $this->step($id, 'submit')->assertRedirect();
        $this->signIn('finance', 1);
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect();
        $first = DB::table(Expenses::PAY)->where('document_id', $id)->value('id');
        $this->post(self::PAGE.'/'.$id.'/bank-discard', ['pay_id' => $first, 'reason' => 'مرجع محجوز مرتين', 'confirm_review' => 1])->assertRedirect();
        $this->assertDatabaseHas(Expenses::DOCS, ['id' => $id, 'state' => 'draft', 'request_key' => $originalKey, 'approved_by' => null]);
        $this->assertDatabaseHas(Expenses::PAY, ['id' => $first, 'state' => 'discarded', 'active_ref_key' => null]);
        $this->step($id, 'submit')->assertRedirect();
        $this->step($id, 'approve', ['reviewed' => 1])->assertRedirect();
        $this->assertDatabaseCount(Expenses::PAY, 2);
        $this->assertDatabaseCount('account_moves', 0);
        $this->assertSame(1, DB::table(Expenses::PAY)->where('document_id', $id)->where('state', 'pending')->count());
    }
}
