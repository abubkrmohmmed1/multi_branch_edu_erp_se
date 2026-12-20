<?php

namespace Tests\Feature;

use App\Services\Accounting\OperatingExpenseService as Expense;
use Carbon\CarbonImmutable;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FinanceYearSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR_START = '2026-09-01';

    private const YEAR_END = '2027-08-31';

    private const B = '/admin/finance/other-revenue';

    private const C = '/admin/finance/expenses';

    private const D = '/admin/reports/financial-ledger';

    private array $expected = [];

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::YEAR_START);
        $this->seed(InitialErpSeeder::class);
    }

    private function at(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 11:00:00'));
    }

    private function as(string $role): void
    {
        // Authenticate afresh on synthetic time changes; real access tokens expire.
        $key = $role.now()->toDateString();
        $this->tokens[$key] ??= $this->postJson('/api/v1/auth/login', ['email' => "$role@madar.edu", 'password' => 'password123'])->assertOk()->json('token');
        $this->withToken($this->tokens[$key])->withHeader('X-Branch-Id', '1');
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', "$role@madar.edu")->value('id'), 'admin_branch_id' => 1]);
    }

    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('synthetic-year-proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aU9sAAAAASUVORK5CYII='));
    }

    private function checkMove(mixed $id, string $date, string $dr, string $cr, int $cents): void
    {
        $this->assertNotNull($id, "$date $dr/$cr missing move link");
        $this->assertArrayNotHasKey($id, $this->expected, 'Two transactions referenced the same journal unexpectedly');
        $this->expected[$id] = [$date, (int) $dr, (int) $cr, $cents];
        $m = DB::table('account_moves')->find($id);
        $this->assertSame([$date, 'SDG', 1, 'posted'], [$m->date, $m->currency_code, $m->branch_id, $m->state]);
        $lines = DB::table('account_move_lines as l')->join('account_accounts as a', 'a.id', '=', 'l.account_id')->where('l.move_id', $id)
            ->where('a.branch_id', 1)->where('l.branch_id', 1)->where('l.currency_code', 'SDG')->orderByDesc('l.debit')->get(['a.code', 'l.debit', 'l.credit', 'l.balance']);
        $this->assertSame([[(int) $dr, $cents, 0, $cents], [(int) $cr, 0, $cents, -$cents]], $lines->map(fn ($l) => [(int) $l->code, $this->cents($l->debit), $this->cents($l->credit), $this->cents($l->balance)])->all());
    }

    private function checkpoint(): void
    {
        $ids = DB::table('account_moves')->where('branch_id', 1)->orderBy('id')->pluck('id')->all();
        $this->assertSame(array_keys($this->expected), $ids, 'Unexpected or missing ledger entry after workflow checkpoint');
        $this->assertDatabaseCount('account_move_lines', 2 * count($ids));
    }

    private function admit(string $label, string $key): int
    {
        $this->as('admin');

        return $this->postJson('/api/v1/students', ['branch_id' => 1, 'student_national_id' => 'SIM-STU-'.$key, 'full_name' => $label,
            'grade_level' => 'الثالث الثانوي', 'guardian_national_id' => 'SIM-GUARD-'.$key, 'guardian_name' => 'ولي أمر تجريبي '.$key,
            'create_portal_accounts' => false])->assertCreated()->json('student_id');
    }

    private function import(string $ref, string $amount, string $date): int
    {
        $this->postJson('/api/v1/bank-reconciliations/import', ['branch_id' => 1, 'bank_name' => 'Synthetic bank', 'bank_account_ref' => 'SIM-SDG',
            'currency_code' => 'SDG', 'entries' => [['reference_no' => $ref, 'amount' => $amount, 'transaction_date' => $date]]])->assertCreated();

        return (int) DB::table('bank_statements')->where('reference_no', $ref)->value('id');
    }

    private function cash(int $invoice, string $ref, string $amount, int $cents): void
    {
        $input = ['amount' => $amount, 'payment_channel' => 'cash', 'reference_no' => $ref];
        $r = $this->postJson("/api/v1/invoices/$invoice/payments", $input)->assertCreated()->json();
        $this->checkMove(DB::table('payments')->where('receipt_number', $r['receipt_number'])->value('move_id'), now()->toDateString(), '1010', '1200', $cents);
        $this->postJson("/api/v1/invoices/$invoice/payments", $input)->assertUnprocessable();
        $this->checkpoint();
    }

    private function draftRevenue(int $category, string $ref, string $amount, string $channel, array $extra = []): int
    {
        $key = (string) Str::uuid();
        $this->post(self::B, ['branch_id' => 1, 'category_id' => $category, 'channel' => $channel, 'received_on' => now()->toDateString(),
            'amount' => $amount, 'currency_code' => 'SDG', 'source' => 'إيراد سنة تجريبية', 'reference_no' => $ref, 'operating_only' => 1, 'request_key' => $key] + $extra)->assertRedirect();
        $id = DB::table('other_revenue_receipts')->where('request_key', $key)->value('id');
        $this->assertNotNull($id);
        $this->checkpoint();

        return (int) $id;
    }

    private function expenseForm(string $kind, string $ref, string $amount, array $extra = []): array
    {
        $date = now()->toDateString();

        return $extra + ['kind' => $kind, 'branch_id' => 1, 'vendor_id' => 1, 'source_ref' => $ref, 'category' => 'صيانة تجريبية',
            'document_on' => $date, 'posting_on' => $date, 'due_on' => $kind === 'bill' ? now()->addDays(7)->toDateString() : null,
            'currency_code' => 'SDG', 'evidence' => $this->proof(), 'ordinary_operating' => 1, 'request_key' => (string) Str::uuid(),
            'items' => [['description' => 'توريد تجريبي', 'quantity' => 1, 'unit_amount' => $amount]]];
    }

    private function expense(string $kind, string $ref, string $amount, int $cents, array $extra = []): int
    {
        $this->as('accountant');
        $form = $this->expenseForm($kind, $ref, $amount, $extra);
        $this->post(self::C, $form)->assertRedirect();
        $id = DB::table(Expense::DOCS)->where('request_key', $form['request_key'])->value('id');
        $this->assertNotNull($id);
        $this->get(self::C.'/'.$id)->assertOk()->assertSee($ref);
        $this->post(self::C, $this->expenseForm($kind, $ref, $amount, $extra))->assertSessionHasErrors('source_ref');
        $this->checkpoint();
        $this->post(self::C."/$id/submit", ['revision' => 1])->assertRedirect(self::C.'/'.$id);
        $this->post(self::C."/$id/approve", ['revision' => 2, 'reviewed' => 1])->assertForbidden();
        $this->checkpoint();
        $this->as('finance');
        $this->post(self::C."/$id/approve", ['revision' => 2, 'reviewed' => 1])->assertRedirect(self::C.'/'.$id);
        $this->checkMove(DB::table(Expense::DOCS)->where('id', $id)->value('move_id'), now()->toDateString(), '5200', $kind === 'bill' ? '2100' : '1010', $cents);
        $this->checkpoint();

        return (int) $id;
    }

    private function expensePay(int $id, string $channel, string $ref, string $amount, int $cents): int
    {
        $input = ['amount' => $amount, 'channel' => $channel, 'recorded_on' => now()->toDateString(), 'reference_no' => $ref,
            'paid_outside' => 1, 'request_key' => (string) Str::uuid()];
        $this->post(self::C."/$id/pay", $input)->assertRedirect(self::C.'/'.$id);
        $this->post(self::C."/$id/pay", $input)->assertRedirect(self::C.'/'.$id);
        $p = DB::table(Expense::PAY)->where('request_key', $input['request_key'])->sole();
        if ($channel === 'cash') {
            $this->checkMove($p->move_id, now()->toDateString(), '2100', '1010', $cents);
        } else {
            $this->assertSame('pending', $p->state);
            $this->assertNull($p->move_id);
        }
        $this->checkpoint();

        return (int) $p->id;
    }

    private function payrollEmployee(): void
    {
        $this->as('hr');
        $this->postJson('/api/v1/employees', ['branch_id' => 1, 'full_name' => 'موظف المدرسة التجريبي', 'email' => 'year-payroll@example.test',
            'job_title' => 'معلم تجريبي', 'role' => 'teacher', 'contract_type' => 'full_time', 'basic_salary' => '75000.10', 'currency_code' => 'SDG', 'hire_date' => self::YEAR_START])->assertCreated();
        $this->checkpoint();
    }

    private function payroll(string $month, array $extra = []): array
    {
        $this->as('hr');

        return $this->postJson('/api/v1/payrolls/generate', $extra + ['branch_id' => 1, 'payroll_month' => $month, 'default_allowance' => '5000.05'])->assertCreated()->json();
    }

    private function phaseD(array $query = [])
    {
        return $this->get(self::D.'?'.http_build_query($query + ['branch_id' => 1, 'from' => self::YEAR_START, 'to' => self::YEAR_END, 'currency' => 'SDG']))->assertOk();
    }

    public function test_matched_school_year_through_reports_and_lock(): void
    {
        $a = $this->admit('طالبة المحاكاة الأولى', 'A001');
        $b = $this->admit('طالب المحاكاة الثاني', 'B002');
        $this->assertNotSame($a, $b);
        $this->assertDatabaseCount('invoices', 0);
        $this->payrollEmployee();
        $this->as('accountant');
        $input = ['student_id' => $a, 'draft' => true, 'request_key' => (string) Str::uuid(), 'items' => [['label' => 'كتب تجريبية', 'amount' => '20000.15']]];
        $i1 = $this->postJson('/api/v1/invoices', $input)->assertCreated()->assertJsonPath('state', 'draft')->json('id');
        $this->postJson('/api/v1/invoices', $input)->assertOk()->assertJsonPath('id', $i1);
        $this->postJson('/api/v1/invoices', array_replace($input, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->checkpoint();
        $this->postJson("/api/v1/invoices/$i1/post-draft")->assertOk()->assertJsonPath('state', 'posted');
        $this->postJson("/api/v1/invoices/$i1/post-draft")->assertOk();
        $this->checkMove(DB::table('invoices')->find($i1)->move_id, self::YEAR_START, '1200', '4000', 127000015);
        $i2 = $this->postJson('/api/v1/invoices', ['student_id' => $b])->assertCreated()->json('id');
        $this->postJson('/api/v1/invoices', ['student_id' => $b])->assertOk()->assertJsonPath('id', $i2);
        $this->checkMove(DB::table('invoices')->find($i2)->move_id, self::YEAR_START, '1200', '4000', 125000000);
        $this->checkpoint();
        $this->at('2026-09-10');
        $this->as('accountant');
        $this->cash($i1, 'YEAR-CASH-A', '450000.10', 45000010);

        $bill = null;
        foreach (range(0, 11) as $offset) {
            $month = CarbonImmutable::parse(self::YEAR_START)->addMonths($offset);
            $m = $month->format('Y-m');
            if ($m === '2026-10') {
                $this->at('2026-10-05');
                $this->as('finance');
                $item = ['label' => 'زي تجريبي', 'amount' => '4500.25', 'reason' => 'قرار رسوم تجريبي', 'request_key' => (string) Str::uuid()];
                $this->postJson("/api/v1/invoices/$i1/annual-items", $item)->assertCreated();
                $this->postJson("/api/v1/invoices/$i1/annual-items", $item)->assertOk();
                $this->checkMove(DB::table('annual_invoice_items')->where('request_key', $item['request_key'])->value('move_id'), now()->toDateString(), '1200', '4000', 450025);
                $this->checkpoint();
                $this->at('2026-10-24');
                $this->as('accountant');
                $p = $this->postJson("/api/v1/invoices/$i1/payments", ['amount' => '824500.30', 'payment_channel' => 'bankak', 'reference_no' => 'YEAR-BNK-A'])->assertCreated()->assertJsonPath('status', 'pending_match')->json('pending_payment_id');
                $this->postJson("/api/v1/bank-payments/$p/confirm", ['statement_id' => 99999])->assertUnprocessable();
                $this->assertSame(45000010, $this->cents(DB::table('invoices')->find($i1)->paid_amount));
                $this->checkpoint();
                $this->as('finance');
                $s = $this->import('YEAR-BNK-A', '824500.30', '2026-10-23');
                $r = $this->postJson("/api/v1/bank-payments/$p/confirm", ['statement_id' => $s])->assertOk()->assertJsonPath('invoice_status', 'paid')->json('receipt_number');
                $this->checkMove(DB::table('payments')->where('receipt_number', $r)->value('move_id'), '2026-10-23', '1020', '1200', 82450030);
                $this->postJson("/api/v1/bank-payments/$p/confirm", ['statement_id' => $s])->assertUnprocessable();
                $this->checkpoint();
            } elseif ($m === '2026-11') {
                $this->at('2026-11-05');
                $this->as('accountant');
                $this->cash($i2, 'YEAR-CASH-B', '350000.22', 35000022);
                $this->as('finance');
                foreach (['ordinary' => 'كافتيريا تجريبية', 'external' => 'استضافة تجريبية'] as $type => $name) {
                    $this->post(self::B.'/categories', ['name' => $name, 'revenue_type' => $type])->assertRedirect();
                }
                $ordinary = DB::table('other_revenue_categories')->where('is_external', false)->value('id');
                $external = DB::table('other_revenue_categories')->where('is_external', true)->value('id');
                $this->as('accountant');
                $id = $this->draftRevenue($ordinary, 'YEAR-OR-CASH', '85000.75', 'cash');
                $this->as('finance');
                $this->post(self::B."/$id/post", ['reviewed' => 1])->assertRedirect(self::B.'/'.$id);
                $this->post(self::B."/$id/post", ['reviewed' => 1])->assertRedirect(self::B.'/'.$id);
                $this->checkMove(DB::table('other_revenue_receipts')->find($id)->move_id, now()->toDateString(), '1010', '4010', 8500075);
                $this->at('2026-11-15');
                $this->as('finance');
                $this->post(self::B, ['branch_id' => 1, 'category_id' => $external, 'channel' => 'bank', 'received_on' => now()->toDateString(), 'amount' => '62500.25', 'currency_code' => 'SDG', 'source' => 'جهة تجريبية', 'reference_no' => 'YEAR-OR-BNK', 'operating_only' => 1, 'request_key' => (string) Str::uuid()])->assertSessionHasErrors(['document_reference', 'evidence']);
                $ext = $this->draftRevenue($external, 'YEAR-OR-BNK', '62500.25', 'bank', ['document_reference' => 'SYN-AGR-0001', 'evidence' => $this->proof()]);
                $this->post(self::B."/$ext/post", ['reviewed' => 1])->assertSessionHasErrors('approver');
                $this->checkpoint();
                $this->as('admin');
                $s = $this->import('YEAR-OR-BNK', '62500.25', '2026-11-15');
                $this->post(self::B."/$ext/post", ['reviewed' => 1, 'statement_id' => $s])->assertRedirect(self::B.'/'.$ext);
                $e = DB::table('other_revenue_receipts')->find($ext);
                $this->assertNotSame($e->created_by, $e->posted_by);
                $this->checkMove($e->move_id, now()->toDateString(), '1020', '4010', 6250025);
                $this->assertDatabaseHas('bank_statements', ['id' => $s, 'move_id' => $e->move_id]);
                $this->checkpoint();
            } elseif ($m === '2026-12') {
                $this->at('2026-12-05');
                $this->as('accountant');
                $this->post(self::C.'/vendors', ['branch_id' => 1, 'vendor_name' => 'مورد سنة المحاكاة'])->assertRedirect(self::C);
                $bill = $this->expense('bill', 'YEAR-VENDOR-001', '240000.30', 24000030);
                $this->at('2026-12-12');
                $this->as('finance');
                $this->expensePay($bill, 'cash', 'YEAR-PAY-1', '40000.10', 4000010);
                $this->get(self::C.'/'.$bill)->assertOk()->assertSee('200000.20');
            } elseif ($m === '2027-01') {
                $this->at('2027-01-11');
                $this->as('finance');
                $id = $this->expensePay($bill, 'bank', 'YEAR-PAY-2', '100000.05', 10000005);
                $this->assertSame(['paid' => 4000010, 'reserved' => 10000005], Expense::balances($bill));
                $this->get(self::C.'/'.$bill)->assertOk()->assertSee('تسديد بنكي قيد المطابقة')->assertSee('200000.20');
                $this->post(self::C."/$bill/bank-confirm", ['pay_id' => $id, 'debit_id' => 9999, 'confirm_review' => 1])->assertSessionHasErrors('debit_id');
                $this->checkpoint();
                $this->at('2027-01-20');
                $this->as('finance');
                $this->post(self::C.'/bank-debits', ['branch_id' => 1, 'currency_code' => 'SDG', 'reference_no' => 'YEAR-PAY-2', 'bank_account_label' => 'مصرف تجريبي',
                    'debited_on' => '2027-01-19', 'amount' => '100000.05', 'evidence' => $this->proof(), 'debit_attested' => 1])->assertRedirect();
                $debit = DB::table(Expense::BANK)->sole()->id;
                $payload = ['pay_id' => $id, 'debit_id' => $debit, 'confirm_review' => 1];
                $this->post(self::C."/$bill/bank-confirm", $payload)->assertRedirect(self::C.'/'.$bill);
                $this->post(self::C."/$bill/bank-confirm", $payload)->assertRedirect(self::C.'/'.$bill);
                $this->checkMove(DB::table(Expense::PAY)->find($id)->move_id, '2027-01-19', '2100', '1020', 10000005);
                $this->checkpoint();
            } elseif ($m === '2027-02') {
                $this->at('2027-02-10');
                $this->as('finance');
                $this->expensePay($bill, 'cash', 'YEAR-PAY-3', '100000.15', 10000015);
                $this->assertSame(['paid' => 24000030, 'reserved' => 0], Expense::balances($bill));
                $this->get(self::C.'?balance=paid')->assertOk()->assertSee('YEAR-VENDOR-001');
            } elseif ($m === '2027-03') {
                $this->at('2027-03-10');
                $this->expense('voucher', 'YEAR-VOUCHER-001', '23000.55', 2300055, ['voucher_channel' => 'cash', 'voucher_payment_ref' => 'YEAR-VOUCHER-PAY']);
            } elseif ($m === '2027-05') {
                $this->at('2027-05-10');
                $this->expense('bill', 'YEAR-VENDOR-OPEN', '70000.30', 7000030);
                $this->get(self::C.'?balance=due')->assertOk()->assertSee('YEAR-VENDOR-OPEN');
            }
            $this->at($month->endOfMonth()->toDateString());
            $run = $this->payroll($m);
            $this->assertSame(8000015, $this->cents($run['total_net']));
            $this->assertSame(8000015, $this->cents($run['total_gross']));
            $this->checkMove(DB::table('account_moves')->where('ref', 'PAY-'.$m.'-'.$run['id'])->sole()->id, now()->toDateString(), '5100', '2200', 8000015);
            $this->getJson('/api/v1/payrolls/'.$run['id'])->assertOk()->assertJsonPath('items.0.net_salary', 80000.15);
            $this->postJson('/api/v1/payrolls/generate', ['branch_id' => 1, 'payroll_month' => $m])->assertUnprocessable();
            $this->checkpoint();
        }
        $this->as('finance');
        $this->getJson('/api/v1/invoices?branch_id=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertDatabaseCount('payments', 3);
        $this->assertDatabaseCount('payroll_runs', 12);
        $this->assertDatabaseCount('operating_expense_documents', 3);
        $this->getJson('/api/v1/reports/overview?branch_id=1&from_date='.self::YEAR_START.'&to_date='.self::YEAR_END)->assertOk()
            ->assertJsonPath('sections.financial.total_billed', 2524500.4)->assertJsonPath('sections.financial.total_collected', 1624500.62)->assertJsonPath('sections.financial.total_outstanding', 899999.78);
        $this->get('/admin/reports?branch_id=1')->assertOk()->assertSee('899,999.78')->assertSee('85000.75')->assertSee('62500.25');
        $lock = ['branch_id' => 1, 'locked_through' => self::YEAR_END, 'reconciliations_reviewed' => true, 'reason' => 'مراجعة سنة المحاكاة'];
        $pending = $this->postJson("/api/v1/invoices/$i2/payments", ['payment_channel' => 'bankak', 'reference_no' => 'YEAR-UNMATCHED', 'amount' => '17.13'])->assertCreated()->json('pending_payment_id');
        $this->postJson('/api/v1/fiscal-closings/close-year')->assertUnprocessable();
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertUnprocessable();
        $this->postJson("/api/v1/bank-review/direct-drafts/$pending/cancel", ['reason' => 'إدخال تجريبي غير مسدد'])->assertOk();
        $before = $this->phaseD()->viewData('data');
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertCreated()->assertJsonPath('locked_through', self::YEAR_END);
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertUnprocessable();
        $this->postJson("/api/v1/invoices/$i2/payments", ['payment_channel' => 'cash', 'reference_no' => 'YEAR-LOCKED', 'amount' => '15.15'])->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->checkpoint();
        $this->assertSame($before, $this->phaseD()->viewData('data'));
        $this->assertSame(array_fill_keys(array_keys($before['coverage']), 0), $before['coverage']);
        $this->assertTrue($before['statements_available']);
        $accounts = collect($before['accounts'])->keyBy('code');
        $expected = [1010 => 72200027, 1020 => 78700050, 1200 => 89999978, 2100 => -7000030, 2200 => -96000180, 4000 => -252450040, 4010 => -14750100, 5100 => 96000180, 5200 => 33300115];
        $this->assertSame($expected, $accounts->map(fn ($r) => $r['closing'])->all());
        $trial = $before['trial'];
        $sumEntries = array_sum(array_column($this->expected, 3));
        $this->assertSame([0, 0, $sumEntries, $sumEntries, 370200350, 370200350], array_values($trial));
        foreach ($expected as $code => $total) {
            $d = $this->phaseD(['view' => 'statement', 'account_id' => $accounts[$code]['id']])->viewData('data');
            $this->assertSame($total, $d['closing']);
            $this->assertSame($total, end($d['statement'])['running']);
        }
        $income = $this->phaseD(['view' => 'income'])->assertSee('1378998.45')->viewData('data')['income'];
        $this->assertSame(267200140, $income['income']['amount']);
        $this->assertSame(129300295, $income['expenses']['amount']);
        $pos = $this->phaseD(['view' => 'position'])->assertSee('2409000.55')->viewData('data')['position'];
        $this->assertSame([240900055, 103000210, 137899845], array_column($pos, 'amount'));
        $compare = ['from' => '2027-06-01', 'compare_from' => '2026-09-01', 'compare_to' => '2027-05-31'];
        $comp = $this->phaseD($compare + ['view' => 'income'])->viewData('data');
        $this->assertSame([0, 267200140, 24000045, 105300250], [$comp['income']['income']['amount'], $comp['income']['income']['comparison'], $comp['income']['expenses']['amount'], $comp['income']['expenses']['comparison']]);
        $scoped = $this->phaseD($compare + ['view' => 'position'])->viewData('data')['position'];
        $this->assertSame([240900055, 79000165, 161899890], array_column($scoped, 'comparison'));
        $this->get(self::D.'?branch_id=1&view=income&export=xlsx&from='.self::YEAR_START.'&to='.self::YEAR_END)->assertDownload('financial-report-income-SDG.xlsx');
        $this->assertCount(26, $this->expected);
    }

    public function test_locked_statement_remains_pending_and_posted_collection_stays_in_its_actual_period(): void
    {
        $this->as('finance');
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->at('2026-09-30');
        $this->as('finance');
        $this->postJson('/api/v1/fiscal-closings/lock-period', ['branch_id' => 1, 'locked_through' => '2026-09-30', 'reconciliations_reviewed' => 1, 'reason' => 'قفل تجريبي قبل وصول كشف البنك'])->assertCreated();
        $this->at('2026-10-02');
        $this->as('finance');
        $draft = $this->postJson("/api/v1/invoices/$i/payments", ['amount' => '10000.25', 'payment_channel' => 'bankak', 'reference_no' => 'LATE-STATEMENT'])->assertCreated()->json('pending_payment_id');
        $stmt = $this->import('LATE-STATEMENT', '10000.25', '2026-09-30');
        $this->getJson('/api/v1/bank-reconciliations?branch_id=1')->assertOk()->assertJsonPath('data.0.match_status', 'review')->assertJsonStructure(['data' => [['accounting_date_issue']]]);
        $this->postJson("/api/v1/bank-payments/$draft/confirm", ['statement_id' => $stmt])->assertUnprocessable()->assertJsonPath('match_status', 'review');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseHas('pending_bank_payments', ['id' => $draft, 'payment_id' => null]);
        // A distinct, valid October deposit confirms in November without shifting the ledger and collection reports.
        $this->at('2026-11-02');
        $this->as('finance');
        $payment = ['amount' => '20000.55', 'payment_channel' => 'bankak', 'reference_no' => 'OCT-STATEMENT'];
        $octDraft = $this->postJson("/api/v1/invoices/$i/payments", $payment)->assertCreated()->json('pending_payment_id');
        $octStmt = $this->import('OCT-STATEMENT', '20000.55', '2026-10-31');
        $id = $this->postJson("/api/v1/bank-payments/$octDraft/confirm", ['statement_id' => $octStmt])->assertOk()->json('payment_id');
        $row = DB::table('payments')->find($id);
        $this->assertSame('2026-10-31', substr($row->paid_at, 0, 10));
        $this->assertSame('2026-11-02', substr($row->created_at, 0, 10));
        $this->assertSame('2026-10-31', DB::table('account_moves')->find($row->move_id)->date);
        $this->assertSame('2026-11-02', substr(DB::table('bank_statements')->find($octStmt)->confirmed_at, 0, 10));
        $this->getJson('/api/v1/reports/overview?branch_id=1&from_date=2026-09-01&to_date=2026-09-30')->assertOk()
            ->assertJsonPath('sections.financial.total_collected', 0)->assertJsonPath('sections.financial.total_outstanding', 1250000)
            ->assertJsonCount(0, 'sections.financial.payments_by_channel');
        $this->getJson('/api/v1/reports/overview?branch_id=1&from_date=2026-10-01&to_date=2026-10-31')->assertOk()
            ->assertJsonPath('sections.financial.total_billed', 0)->assertJsonPath('sections.financial.total_collected', 20000.55)
            ->assertJsonPath('sections.financial.payments_by_channel.0.total', 20000.55)->assertJsonPath('sections.financial.total_outstanding', 1229999.45);
        $this->getJson('/api/v1/reports/overview?branch_id=1&from_date=2026-11-01&to_date=2026-11-02')->assertOk()
            ->assertJsonPath('sections.financial.total_collected', 0)->assertJsonCount(0, 'sections.financial.payments_by_channel');
    }

    public function test_bank_deposit_before_issue_or_after_reallocation_requires_explicit_finance_review(): void
    {
        $this->at('2026-09-02');
        $this->as('finance');
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $before = $this->postJson("/api/v1/invoices/$i/payments", ['amount' => '25.15', 'payment_channel' => 'bankak', 'reference_no' => 'PRE-ISSUE'])->assertCreated()->json('pending_payment_id');
        $beforeStmt = $this->import('PRE-ISSUE', '25.15', '2026-09-01');
        $this->postJson("/api/v1/bank-payments/$before/confirm", ['statement_id' => $beforeStmt])->assertUnprocessable()->assertJsonPath('match_status', 'review');
        $this->at('2026-09-10');
        $this->as('finance');
        $this->postJson("/api/v1/invoices/$i/credit-note", ['amount' => '30.25', 'request_key' => (string) Str::uuid(), 'reason' => 'تخفيض لاحق مثبت'])->assertCreated();
        $after = $this->postJson("/api/v1/invoices/$i/payments", ['amount' => '100.10', 'payment_channel' => 'bankak', 'reference_no' => 'BEFORE-CREDIT'])->assertCreated()->json('pending_payment_id');
        $afterStmt = $this->import('BEFORE-CREDIT', '100.10', '2026-09-05');
        $this->postJson("/api/v1/bank-payments/$after/confirm", ['statement_id' => $afterStmt])->assertUnprocessable()->assertJsonPath('match_status', 'review');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('account_moves', 2);
    }

    public function test_cash_retry_needs_identity_and_replays_same_receipt_even_after_full_payment(): void
    {
        $this->as('accountant');
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $url = "/api/v1/invoices/$i/payments";
        $payload = ['amount' => '1250000.00', 'payment_channel' => 'cash'];
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $payload['request_key'] = (string) Str::uuid();
        $receipt = $this->postJson($url, $payload)->assertCreated()->json('receipt_number');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('receipt_number', $receipt)->assertJsonPath('idempotent_replay', true);
        $this->postJson($url, array_replace($payload, ['amount' => '1249999.99']))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('account_moves', 2);
    }

    public function test_payroll_accrual_splits_third_party_liabilities_and_rejects_wrong_periods(): void
    {
        $this->payrollEmployee();
        DB::table('financial_settings')->updateOrInsert(['branch_id' => 1], ['payroll_social_insurance_percent' => '2.00', 'payroll_income_tax_percent' => '5.00']);
        DB::table('employee_attendances')->insert(['branch_id' => 1, 'employee_id' => DB::table('employees')->sole()->id,
            'attendance_date' => '2026-09-10', 'status' => 'absent', 'created_at' => now()]);
        $this->at('2026-10-02');
        $this->as('hr');
        $pay = '/api/v1/payrolls/generate';
        $this->postJson($pay, ['branch_id' => 1, 'payroll_month' => '2026-08'])->assertUnprocessable()->assertJsonValidationErrors('payroll_month');
        $this->postJson($pay, ['branch_id' => 1, 'payroll_month' => '2026-10'])->assertUnprocessable()->assertJsonValidationErrors('payroll_month');
        $this->postJson($pay, ['branch_id' => 1, 'payroll_month' => '2026-09', 'default_deduction' => '0.01'])->assertUnprocessable()->assertJsonValidationErrors('default_deduction');
        $september = $this->payroll('2026-09');
        $move = DB::table('account_moves')->where('ref', 'PAY-2026-09-'.$september['id'])->sole();
        $this->assertSame('2026-09-30', $move->date);
        $this->assertSame([8000015, 800001, 7200014], array_map(fn ($field) => $this->cents($september[$field]), ['total_gross', 'total_deductions', 'total_net']));
        $this->as('finance');
        $d = $this->phaseD(['view' => 'position', 'to' => '2026-09-30'])->viewData('data');
        $balances = collect($d['accounts'])->keyBy('code')->map(fn ($row) => $row['closing'])->all();
        $this->assertSame([2200 => -7200014, 2210 => -400001, 2220 => -150000, 5100 => 7750015], $balances);
        $this->assertSame(0, $d['coverage']['payroll']);
        $this->postJson('/api/v1/fiscal-closings/lock-period', ['branch_id' => 1, 'locked_through' => '2026-09-30', 'reconciliations_reviewed' => 1, 'reason' => 'قفل تجريبي لشهر سبتمبر'])->assertCreated();
        $this->as('hr');
        $this->postJson($pay, ['branch_id' => 1, 'payroll_month' => '2026-08'])->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseCount('payroll_runs', 1);
    }

    public function test_posting_a_draft_later_keeps_earlier_period_statements_available(): void
    {
        $this->as('finance');
        $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated();
        $b = $this->admit('طالب الفاتورة المؤجلة التجريبي', 'LATE');
        $this->at('2026-09-30');
        $this->as('accountant');
        $d = $this->postJson('/api/v1/invoices', ['student_id' => $b, 'draft' => true, 'request_key' => (string) Str::uuid()])->assertCreated()->json('id');
        $this->as('finance');
        $before = $this->phaseD(['view' => 'position', 'to' => '2026-09-30'])->viewData('data');
        $this->assertTrue($before['statements_available']);
        $this->at('2026-10-02');
        $this->as('finance');
        $this->postJson("/api/v1/invoices/$d/post-draft")->assertOk()->assertJsonPath('print_issued_on', '2026-10-02');
        $historical = $this->phaseD(['view' => 'position', 'to' => '2026-09-30'])->assertDontSee('فواتير طلاب بلا قيد صالح')->viewData('data');
        $this->assertSame($before['position'], $historical['position']);
        $this->assertTrue($historical['statements_available']);
        $end = $this->phaseD(['view' => 'position', 'to' => '2026-10-02'])->viewData('data');
        $this->assertTrue($end['statements_available']);
        $this->assertSame(250000000, $end['position']['assets']['amount']);
    }

    public function test_future_statement_cannot_confirm_student_receipt_early(): void
    {
        $this->as('finance');
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $ref = 'SIM-FUTURE-STMT';
        $draft = $this->postJson("/api/v1/invoices/$i/payments", ['amount' => '33.09', 'payment_channel' => 'bankak', 'reference_no' => $ref])->assertCreated()->json('pending_payment_id');
        $stmt = $this->import($ref, '33.09', '2026-10-01');
        $this->postJson("/api/v1/bank-payments/$draft/confirm", ['statement_id' => $stmt])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('account_moves', 1);
        $this->at('2026-10-01');
        $this->as('finance');
        $this->postJson("/api/v1/bank-payments/$draft/confirm", ['statement_id' => $stmt])->assertOk();
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_optional_tax_is_a_liability_and_global_reports_never_sum_currencies(): void
    {
        $this->as('admin');
        $settings = $this->getJson('/api/v1/financial-settings?branch_id=1')->assertOk()->assertJsonPath('settings.invoice_tax_enabled', false)->json('settings');
        $this->putJson('/api/v1/financial-settings', ['branch_id' => 1, 'invoice_tax_enabled' => true, 'tax_vat_percent' => 5] + $settings)->assertOk();
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->assertJsonPath('net_amount', 1312500)->json('id');
        $r = $this->phaseD(['view' => 'income', 'to' => self::YEAR_START])->viewData('data');
        $this->assertSame(125000000, $r['income']['income']['amount']);
        $this->assertSame(6250000, $r['position']['liabilities']['amount']);
        $this->assertTrue($r['statements_available']);
        $this->postJson("/api/v1/invoices/$i/credit-note", ['amount' => '105.00', 'request_key' => (string) Str::uuid(), 'reason' => 'اختبار ضريبة الإشعار'])->assertUnprocessable()->assertJsonValidationErrors('invoice_tax_amount');
        $this->postJson("/api/v1/invoices/$i/credit-note", ['amount' => '105.00', 'invoice_tax_amount' => '5.00', 'request_key' => (string) Str::uuid(), 'reason' => 'اختبار ضريبة الإشعار'])->assertCreated();
        $r = $this->phaseD(['view' => 'position', 'to' => self::YEAR_START])->viewData('data');
        $this->assertSame(6249500, $r['position']['liabilities']['amount']);
        $this->assertSame(124990000, $r['income']['income']['amount']);
        $this->postJson('/api/v1/fee-structures', ['branch_id' => 3, 'grade_level' => 'الثالث الثانوي', 'academic_year' => '2026-2027', 'tuition_amount' => '45000.50', 'currency_code' => 'EGP'])->assertCreated();
        $s = $this->postJson('/api/v1/students', ['branch_id' => 3, 'student_national_id' => 'SIM-CCC0', 'full_name' => 'طالب فرع اختباري ثالث', 'grade_level' => 'الثالث الثانوي', 'guardian_national_id' => 'SIM-CCCG', 'guardian_name' => 'ولي أمر الفرع التجريبي', 'create_portal_accounts' => false])->assertCreated()->json('student_id');
        $this->withHeader('X-Branch-Id', '3')->postJson('/api/v1/invoices', ['student_id' => $s])->assertCreated()->assertJsonPath('net_amount', 45000.5);
        $global = $this->getJson('/api/v1/reports/overview')->assertOk()->assertJsonPath('sections.financial.scope_has_multiple_currencies', true)->json('sections.financial');
        $curr = array_column($global['currency_totals'], 'total_billed', 'currency_code');
        $this->assertSame([null, 1312395, 45000.5], [$global['total_billed'], $curr['SDG'], $curr['EGP']]);
        $this->assertNull($global['total_collected']);
        $this->assertSame([], $global['trial_balance']);
    }

    public function test_student_overpayment_credit_then_applied_and_credit_note_do_not_create_cash_twice(): void
    {
        $this->as('finance');
        $i = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $draft = $this->postJson("/api/v1/invoices/$i/payments", ['amount' => '1250050.15', 'payment_channel' => 'bankak', 'reference_no' => 'SIM-YEAR-CREDIT'])->assertCreated()->json('pending_payment_id');
        $stmt = $this->import('SIM-YEAR-CREDIT', '1250050.15', self::YEAR_START);
        $this->postJson("/api/v1/bank-payments/$draft/confirm", ['statement_id' => $stmt])->assertUnprocessable();
        $this->postJson("/api/v1/bank-payments/$draft/confirm", ['statement_id' => $stmt, 'expected_student_credit' => '50.15'])->assertOk();
        $credit = DB::table('student_credit_entries')->sole();
        $this->assertSame(5015, $this->cents($credit->available_amount));
        $d = $this->phaseD(['view' => 'position', 'to' => self::YEAR_START])->viewData('data');
        $this->assertSame(5015, $d['position']['liabilities']['amount']);
        $this->at('2027-09-08');
        $this->as('finance');
        $this->postJson('/api/v1/fee-structures', ['branch_id' => 1, 'grade_level' => 'الثالث الثانوي', 'academic_year' => '2027-2028', 'tuition_amount' => '20.10', 'currency_code' => 'SDG'])->assertCreated();
        $extra = $this->postJson('/api/v1/invoices', ['student_id' => 1, 'academic_year' => '2027-2028'])->assertCreated()->json('id');
        $allocation = ['invoice_id' => $extra, 'amount' => '20.10', 'request_key' => (string) Str::uuid(), 'reason' => 'استخدام رصيد تجريبي'];
        $this->postJson('/api/v1/student-credits/'.$credit->id.'/allocate', $allocation)->assertCreated();
        $this->postJson('/api/v1/student-credits/'.$credit->id.'/allocate', $allocation)->assertOk();
        $this->postJson("/api/v1/invoices/$i/credit-note", ['amount' => '5.05', 'request_key' => (string) Str::uuid(), 'reason' => 'إشعار دائن تجريبي بعد السداد'])->assertCreated();
        $this->assertDatabaseCount('payments', 1);
        $d = $this->phaseD(['view' => 'position', 'to' => '2027-09-08'])->viewData('data');
        $by = collect($d['accounts'])->keyBy('code');
        $this->assertSame([125005015, 0, -3510, -125001505], [$by[1020]['closing'], $by[1200]['closing'], $by[2300]['closing'], $by[4000]['closing']]);
        $this->assertTrue($d['statements_available']);
    }
}
