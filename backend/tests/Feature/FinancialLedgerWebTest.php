<?php

namespace Tests\Feature;

use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\OperatingExpenseService as Expenses;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

final class FinancialLedgerWebTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/reports/financial-ledger';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 30));
        $this->seed(InitialErpSeeder::class);
    }

    private function role(string $role, ?int $branch = null): void
    {
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', "$role@madar.edu")->value('id'), 'admin_branch_id' => $branch]);
    }

    private function report(array $values = [])
    {
        return $this->get(self::URL.'?'.http_build_query($values + ['from' => '2026-12-16', 'to' => '2026-12-20', 'currency' => 'SDG']));
    }

    private function account(string $code, int $branch = 1): int
    {
        return (int) DB::table('account_accounts')->where(['branch_id' => $branch, 'code' => $code])->value('id');
    }

    private function move(string $date, string $from, string $to, string $amount, int $branch = 1, string $currency = 'SDG', string $ref = 'REPORT-QA'): int
    {
        return app(JournalPostingService::class)->postMove($branch, 'GEN', 'entry', $date, $currency, [
            ['account_code' => $from, 'name' => 'حركة تجريبية', 'debit' => $amount], ['account_code' => $to, 'credit' => $amount],
        ], $ref);
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('synthetic-proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aU9sAAAAASUVORK5CYII='));
    }

    private function phaseBAndC(): void
    {
        $this->role('accountant');
        DB::table('other_revenue_categories')->insert(['id' => 1, 'name' => 'كافتيريا تجريبية', 'name_key' => 'كافتيريا تجريبية', 'created_at' => now(), 'updated_at' => now()]);
        $revenue = '/admin/finance/other-revenue';
        $this->post($revenue, ['branch_id' => 1, 'category_id' => 1, 'channel' => 'cash', 'received_on' => '2026-12-18', 'amount' => '2400.15',
            'currency_code' => 'SDG', 'source' => 'قبض تجريبي', 'reference_no' => 'CASH-001', 'operating_only' => 1, 'request_key' => (string) Str::uuid()])->assertRedirect($revenue.'/1');
        $expense = '/admin/finance/expenses';
        $this->post($expense.'/vendors', ['branch_id' => 1, 'vendor_name' => 'مورد الصيانة التجريبي'])->assertRedirect($expense);
        $this->post($expense, ['kind' => 'bill', 'branch_id' => 1, 'vendor_id' => 1, 'source_ref' => 'SUP-001', 'category' => 'صيانة',
            'document_on' => '2026-12-16', 'posting_on' => '2026-12-16', 'due_on' => '2026-12-19', 'currency_code' => 'SDG',
            'evidence' => $this->proof(), 'ordinary_operating' => 1, 'request_key' => (string) Str::uuid(),
            'items' => [['description' => 'صيانة أجهزة', 'quantity' => 2, 'unit_amount' => '120.15']]])->assertRedirect($expense.'/1');
        $this->post($expense.'/1/submit', ['revision' => 1])->assertRedirect($expense.'/1');
        $this->role('finance', 1);
        $this->post($revenue.'/1/post', ['reviewed' => 1])->assertRedirect($revenue.'/1');
        $this->post($expense.'/1/approve', ['reviewed' => 1, 'revision' => 2])->assertRedirect($expense.'/1');
        foreach (['cash' => '40.15', 'bank' => '100.05'] as $channel => $amount) {
            $this->post($expense.'/1/pay', ['amount' => $amount, 'channel' => $channel, 'recorded_on' => '2026-12-19',
                'reference_no' => 'OUT-QA-'.$channel, 'paid_outside' => 1, 'request_key' => (string) Str::uuid()])->assertRedirect($expense.'/1');
        }
    }

    public function test_phase_b_and_c_flow_to_trial_account_income_and_position_only_when_posted(): void
    {
        $this->phaseBAndC();
        $this->move('2026-12-10', '1200', '4000', '500.12');
        $this->move('2026-12-18', '1010', '2300', '75.09');
        $this->move('2026-12-21', '1010', '4010', '87654.32');
        $this->move('2026-12-18', '1010', '4010', '72584.32', 1, 'SAR');
        $this->move('2026-12-18', '1010', '4010', '39584.32', 2);
        $draft = $this->move('2026-12-19', '1010', '4010', '60124.32');
        DB::table('account_moves')->where('id', $draft)->update(['state' => 'draft']);
        $response = $this->report(['compare_from' => '2026-12-01', 'compare_to' => '2026-12-15']);
        $response->assertOk()->assertSee('المدين يساوي الدائن')->assertSee('500.12')->assertDontSee('87654.32')->assertDontSee('72584.32')->assertDontSee('60124.32')->assertDontSee('39584.32');
        $d = $response->viewData('data');
        $this->assertSame(['open_debit' => 50012, 'open_credit' => 50012, 'movement_debit' => 275569, 'movement_credit' => 275569,
            'close_debit' => 317551, 'close_credit' => 317551], $d['trial']);
        $this->assertSame(240015, $d['accounts'][$this->account('4010')]['movement_credit']);
        $this->assertSame(-50012, $d['accounts'][$this->account('4000')]['opening']);
        $this->assertSame(24030, $d['income']['expenses']['amount']);
        $this->assertSame(20015 + 7509, $d['position']['liabilities']['amount']);
        $this->assertSame(50012 + 240015 - 24030, $d['position']['equity']['amount']);
        $this->assertSame(50012, $d['position']['assets']['comparison']);
        $this->assertSame(50012, $d['income']['income']['comparison']);
        $this->assertTrue($d['statements_available']);
        $this->report(['view' => 'income'])->assertOk()->assertSee('2159.85')->assertSee('4010')->assertSee('5200');
        $this->report(['view' => 'statement', 'account_id' => $this->account('4010')])->assertOk()->assertSee('OR-0001-00000001')->assertSee('/admin/finance/other-revenue/1');
        $this->report(['view' => 'statement', 'account_id' => $this->account('2100')])->assertOk()->assertSee('-200.15')->assertSee('/admin/finance/expenses/1')->assertDontSee('OUT-QA-bank');
        $payId = DB::table(Expenses::PAY)->where('state', 'pending')->value('id');
        $this->post('/admin/finance/expenses/bank-debits', ['branch_id' => 1, 'currency_code' => 'SDG', 'reference_no' => 'OUT-QA-bank',
            'bank_account_label' => 'بنك المثال', 'debited_on' => '2026-12-20', 'amount' => '100.05', 'evidence' => $this->proof(), 'debit_attested' => 1])->assertRedirect();
        $this->post('/admin/finance/expenses/1/bank-confirm', ['pay_id' => $payId, 'debit_id' => 1, 'confirm_review' => 1])->assertRedirect('/admin/finance/expenses/1');
        $position = $this->report(['view' => 'position'])->assertOk()->assertSee('100.10')->assertSee('75.09')->viewData('data');
        $this->assertSame(10010 + 7509, $position['position']['liabilities']['amount']);
        $this->assertSame(24030, $position['income']['expenses']['amount']);
        $this->assertSame($position['position']['assets']['amount'], $position['position']['liabilities']['amount'] + $position['position']['equity']['amount']);
    }

    public function test_reversal_respects_its_own_date_and_missing_reversal_is_flagged(): void
    {
        $this->phaseBAndC();
        $this->post('/admin/finance/other-revenue/1/correct', ['kind' => 'cash_error', 'effective_on' => '2026-12-20', 'expected_correction' => 0,
            'reason' => 'ثبت أن السند قُيّد مرتين', 'request_key' => (string) Str::uuid(), 'correct_without_refund' => 1])->assertRedirect('/admin/finance/other-revenue/1');
        $before = $this->report(['view' => 'income', 'to' => '2026-12-19'])->assertOk()->viewData('data');
        $after = $this->report(['view' => 'income'])->assertOk()->viewData('data');
        $this->assertSame(240015, $before['income']['income']['amount']);
        $this->assertSame(0, $after['income']['income']['amount']);
        $this->assertTrue($after['statements_available']);
        DB::table('other_revenue_corrections')->update(['move_id' => null]);
        $this->report(['view' => 'income'])->assertOk()->assertSee('إيرادات أخرى بلا قيد صالح')->assertDontSee('صافي نتيجة الفترة');
        $this->report(['view' => 'income', 'to' => '2026-12-19'])->assertOk()->assertSee('صافي نتيجة الفترة');
    }

    public function test_existing_balanced_transfer_into_equity_is_not_counted_twice_and_income_is_withheld_if_ambiguous(): void
    {
        $this->role('accountant');
        $this->move('2026-12-10', '1010', '4000', '150.00');
        $this->move('2026-12-15', '4000', '3100', '150.00');
        $this->move('2026-12-18', '1010', '4010', '95.00');
        $d = $this->report(['view' => 'position'])->assertOk()->assertSee('245.00')->viewData('data');
        $this->assertSame([15000, 9500], array_column($d['position']['equity']['rows'], 'amount'));
        $this->report(['view' => 'income'])->assertOk()->assertSee('95.00');
        $this->report(['view' => 'income', 'compare_from' => '2026-12-01', 'compare_to' => '2026-12-15'])->assertOk()
            ->assertSee('قائمة الدخل تحتاج مراجعة')->assertDontSee('صافي نتيجة الفترة');
        $this->report(['view' => 'income', 'from' => '2026-12-01', 'export' => 'xlsx'])->assertUnprocessable();
    }

    public function test_source_gaps_bad_account_mapping_invalid_moves_and_orphans_are_distinguished(): void
    {
        $this->role('accountant');
        $move = $this->move('2026-12-10', '1010', '2300', '150.25');
        DB::table('account_accounts')->where('id', $this->account('2300'))->update(['account_type' => 'income']);
        $this->report(['view' => 'position'])->assertOk()->assertSee('حسابات لا يغطيها تصنيف القوائم')->assertDontSee('150.25');
        DB::table('account_accounts')->where('id', $this->account('2300'))->update(['account_type' => 'liability_payable']);
        DB::table('invoices')->insert(['branch_id' => 1, 'student_id' => 1, 'invoice_number' => 'LEGACY-NO-MOVE', 'academic_year' => '2026-2027',
            'gross_amount' => '23.31', 'net_amount' => '23.31', 'discount_amount' => 0, 'paid_amount' => 0, 'currency_code' => 'SDG',
            'status' => 'unpaid', 'state' => 'posted', 'created_at' => '2026-12-12 10:00:00', 'updated_at' => now()]);
        DB::table('fiscal_closings')->insert(['branch_id' => 1, 'closed_year' => '2025-2026', 'next_year' => '2026-2027', 'total_carried_balance' => '18.00', 'closed_at' => '2026-12-13 10:00:00']);
        $this->report(['view' => 'position'])->assertOk()->assertSee('فواتير طلاب بلا قيد صالح')->assertSee('ترحيلات قديمة للأرصدة تحتاج مراجعة')->assertDontSee('150.25');
        $this->report()->assertOk()->assertSee('150.25');
        $this->report(['view' => 'position', 'export' => 'xlsx'])->assertUnprocessable();
        $line = DB::table('account_move_lines')->where('move_id', $move)->first();
        DB::table('account_move_lines')->where('id', $line->id)->update(['currency_code' => 'SAR']);
        $this->report()->assertOk()->assertSee('قيود غير متوازنة أو غير مكتملة')->assertDontSee('150.25');
        $this->report(['export' => 'xlsx'])->assertUnprocessable();
        DB::table('account_move_lines')->where('id', $line->id)->update(['currency_code' => 'SDG', 'move_id' => 9999]);
        $this->report()->assertOk()->assertSee('أسطر بلا قيد');
    }

    public function test_scope_validation_paging_and_excel_preserve_financial_data_types(): void
    {
        $this->get(self::URL)->assertRedirect('/admin/login');
        $this->role('teacher');
        $this->report(['export' => 'xlsx'])->assertForbidden();
        $this->role('finance');
        $this->get(self::URL)->assertOk()->assertSee('اختر فرعاً أولاً');
        $this->role('accountant');
        $this->get(self::URL)->assertOk()->assertSee('لا توجد قيود مرحّلة');
        $this->move('2026-12-10', '1010', '3100', '35.01');
        for ($i = 0; $i < 36; $i++) {
            $this->move('2026-12-18', '1010', '4010', '2.11', ref: '=1+1');
        }
        $this->move('2026-12-18', '1010', '4010', '38452.32', 2);
        $this->report(['view' => 'statement', 'account_id' => $this->account('1010', 2)])->assertNotFound();
        $this->report(['view' => 'trial', 'branch_id' => 2])->assertForbidden();
        $this->report(['view' => 'trial'])->assertOk()->assertDontSee('38452.32');
        $account = $this->account('1010');
        $d = $this->report(['view' => 'statement', 'account_id' => $account, 'line_page' => 2])->assertOk()->assertSee('السابق')->viewData('data');
        $this->assertCount(1, $d['statement']);
        $this->assertSame(3501 + 36 * 211, $d['statement'][0]['running']);
        $this->report(['compare_to' => '2026-12-14'])->assertSessionHasErrors('compare_from');
        $this->get(self::URL.'?view=income&compare_from=2026-12-01&compare_to=2026-12-15')->assertSessionHasErrors(['from', 'to']);
        $r = $this->report(['view' => 'statement', 'account_id' => $account, 'line_page' => 2, 'export' => 'xlsx']);
        $r->assertOk()->assertDownload('financial-report-statement-SDG.xlsx')->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $r->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('rightToLeft="1"', $sheet);
            $this->assertStringContainsString('<v>110.97</v>', $sheet);
            $this->assertSame(36, substr_count($sheet, '>='.'1+1<'));
            $this->assertStringNotContainsString('<f>', $sheet);
        } finally {
            $zip->close();
            unlink($path);
        }
    }
}
