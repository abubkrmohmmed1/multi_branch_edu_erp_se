<?php

namespace Tests\Feature;

use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\OtherRevenueService;
use App\Services\PermissionCatalog;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OtherRevenueTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/admin/finance/other-revenue';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 0));
        $this->seed(InitialErpSeeder::class);
        $this->assertDatabaseCount('other_revenue_categories', 0); // The application seeds no category catalog.
        foreach ([1 => 'الكافتيريا اليومية', 2 => 'إيجارات تجريبية', 3 => 'نشاط داخلي'] as $id => $name) {
            DB::table('other_revenue_categories')->insert(['id' => $id, 'name' => $name, 'name_key' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function signIn(string $role, ?int $branch = null): int
    {
        $id = (int) DB::table('users')->where('email', "$role@madar.edu")->value('id');
        $this->withSession(['admin_user_id' => $id, 'admin_branch_id' => $branch]);

        return $id;
    }

    private function signInApi(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'email' => "$role@madar.edu", 'password' => 'password123',
        ])->assertOk()->json('token'));
    }

    private function form(array $changes = []): array
    {
        return array_replace([
            'branch_id' => 1, 'category_id' => 1, 'channel' => 'cash', 'received_on' => '2026-12-19',
            'amount' => '2400.15', 'currency_code' => 'SDG', 'source' => 'تحصيل الكافتيريا التجريبي',
            'reference_no' => 'CASH-001', 'operating_only' => '1', 'request_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function draft(array $changes = []): int
    {
        $input = $this->form($changes);
        $this->post(self::PAGE, $input)->assertRedirect();
        $id = (int) DB::table('other_revenue_receipts')->where('request_key', $input['request_key'])->value('id');
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function statement(array $changes = []): int
    {
        return DB::table('bank_statements')->insertGetId(array_replace([
            'branch_id' => 1, 'bank_name' => 'QA bank', 'bank_account_ref' => 'QA-1234', 'currency_code' => 'SDG',
            'reference_no' => 'BANK-001', 'amount' => '8500.25', 'transaction_date' => '2026-12-19',
            'match_status' => 'unmatched', 'created_at' => now(), 'updated_at' => now(),
        ], $changes));
    }

    private function bankDraft(array $changes = []): int
    {
        return $this->draft(array_replace([
            'category_id' => 2, 'channel' => 'bank', 'amount' => '8500.25', 'reference_no' => 'BANK-001', 'source' => 'إيجار قاعة تجريبي',
        ], $changes));
    }

    public function test_cash_draft_retry_approval_and_reporting_leave_tuition_unmodified(): void
    {
        $accountant = $this->signIn('accountant');
        $form = $this->form();
        $this->get(self::PAGE)->assertOk()->assertSee('تسجيل مسودة قبض')->assertDontSee('اعتماد وترحيل السند');
        $this->post(self::PAGE, $form)->assertRedirect(self::PAGE.'/1');
        $this->post(self::PAGE, $form)->assertRedirect(self::PAGE.'/1');
        $this->post(self::PAGE, array_replace($form, ['amount' => '2400.16']))->assertSessionHasErrors('request_key');
        $this->post(self::PAGE, $this->form(['reference_no' => 'cash-٠٠١']))->assertSessionHasErrors('reference_no');
        $this->assertDatabaseCount('other_revenue_receipts', 1);
        $this->assertDatabaseHas('other_revenue_receipts', ['created_by' => $accountant, 'state' => 'draft', 'amount_cents' => 240015, 'receipt_number' => null, 'move_id' => null]);
        $this->assertDatabaseCount('account_moves', 0);
        $this->get('/admin/reports')->assertOk()->assertSee('لا توجد سندات إيراد مرحّلة');
        $this->get(self::PAGE.'/1')->assertOk()->assertSee('بانتظار اعتماد الإدارة المالية');
        $this->post(self::PAGE.'/1/post', ['reviewed' => '1'])->assertForbidden();

        $finance = $this->signIn('finance', 1);
        $this->post(self::PAGE.'/1/post')->assertSessionHasErrors('reviewed');
        $this->post(self::PAGE.'/1/post', ['reviewed' => '1'])->assertRedirect(self::PAGE.'/1');
        $this->post(self::PAGE.'/1/post', ['reviewed' => '1'])->assertRedirect(self::PAGE.'/1');
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseCount('account_move_lines', 2);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('other_revenue_receipts', ['posted_by' => $finance, 'state' => 'posted', 'receipt_number' => 'OR-0001-00000001', 'move_id' => 1]);
        foreach (['1010' => ['debit' => 2400.15, 'credit' => 0], '4010' => ['debit' => 0, 'credit' => 2400.15]] as $code => $amounts) {
            $this->assertDatabaseHas('account_move_lines', ['branch_id' => 1, 'move_id' => 1, 'currency_code' => 'SDG',
                'account_id' => DB::table('account_accounts')->where('code', $code)->value('id')] + $amounts);
        }
        $this->assertDatabaseHas('account_moves', ['ref' => 'OR-0001-00000001', 'partner_type' => 'other_revenue', 'partner_id' => null, 'date' => '2026-12-19']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'other_revenue_drafted')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'other_revenue_posted')->count());
        $this->get(self::PAGE.'/1')->assertOk()->assertSee('سند قبض إيراد آخر')->assertSee('طباعة السند')->assertSee('OR-0001-00000001');
        $originalApprover = DB::table('users')->where('id', $finance)->value('name');
        DB::table('users')->where('id', $finance)->update(['name' => 'اسم جديد بعد الترحيل']);
        $this->get(self::PAGE.'/1')->assertOk()->assertSee($originalApprover);
        $this->get('/admin/reports')->assertOk()->assertSee('الإيرادات الأخرى المرحّلة')->assertSee('2400.15');
        $this->get(self::PAGE.'?from_date=2026-12-20')->assertOk()->assertDontSee('2400.15');
        $this->get(self::PAGE.'?to_date=2026-12-19&state=draft')->assertOk()->assertSee('2400.15')->assertDontSee('OR-0001-00000001');
        $this->post(self::PAGE.'/1/discard', ['reason' => 'خطأ'])->assertSessionHasErrors('state');
        $this->signInApi('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertDontSee('OR-0001-00000001')->assertJsonCount(0, 'invoices');
    }

    public function test_bank_uses_one_statement_and_cannot_become_student_payment(): void
    {
        $this->signIn('accountant');
        $id = $this->bankDraft();
        $this->signIn('finance', 1);
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('الترحيل متوقف')->assertDontSee('اعتماد وترحيل السند');
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => 1])->assertSessionHasErrors('statement_id');
        $statement = $this->statement();
        $duplicate = $this->statement(['reference_no' => ' BANK-٠٠١ ']);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement])->assertSessionHasErrors('statement_id');
        DB::table('bank_statements')->where('id', $duplicate)->delete();
        foreach (['branch_id' => 2, 'currency_code' => 'SAR', 'amount' => '8500.24', 'transaction_date' => '2026-12-20', 'excluded_at' => now()] as $field => $bad) {
            $old = DB::table('bank_statements')->where('id', $statement)->value($field);
            DB::table('bank_statements')->where('id', $statement)->update([$field => $bad]);
            $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement])->assertSessionHasErrors('statement_id');
            DB::table('bank_statements')->where('id', $statement)->update([$field => $old]);
        }
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('بند كشف مطابق')->assertSee('1234')->assertDontSee('QA-1234');
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement + 1])->assertSessionHasErrors('statement_id');
        $this->assertDatabaseCount('account_moves', 0);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement])->assertRedirect(self::PAGE.'/'.$id);
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'match_status' => 'matched', 'reconciled' => true, 'move_id' => 1, 'matched_payment_id' => null]);
        $this->assertDatabaseHas('other_revenue_receipts', ['id' => $id, 'bank_statement_id' => $statement, 'state' => 'posted']);
        $this->assertDatabaseHas('account_move_lines', ['move_id' => 1, 'account_id' => DB::table('account_accounts')->where('code', '1020')->value('id'), 'debit' => 8500.25]);
        $this->assertDatabaseCount('payments', 0);
        $bank = app(BankPaymentService::class)->classify(DB::table('bank_statements')->get())->first();
        $this->assertSame('matched', $bank->match_status);
        $this->assertSame('OR-0001-00000001', $bank->other_revenue_receipt_number);
        $this->signInApi('accountant');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->postJson("/api/v1/invoices/{$invoice}/payments", ['payment_channel' => 'bankak', 'amount' => '8500.25', 'reference_no' => 'BANK-٠٠١'])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_pending_student_bank_evidence_blocks_other_revenue(): void
    {
        $this->signIn('accountant');
        $id = $this->bankDraft();
        $statement = $this->statement();
        $this->signInApi('accountant');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->postJson("/api/v1/invoices/{$invoice}/payments", ['payment_channel' => 'bankak', 'amount' => '8500.25', 'reference_no' => 'BANK-001'])->assertCreated()->assertJsonPath('status', 'pending_match');
        $this->signIn('finance', 1);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement])->assertSessionHasErrors('statement_id');
        $this->assertDatabaseHas('other_revenue_receipts', ['id' => $id, 'state' => 'draft', 'move_id' => null]);
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'confirmed_at' => null]);
        $this->assertDatabaseCount('account_moves', 1); // Student invoice issuance only.
    }

    public function test_period_close_and_wrong_ledger_currency_cannot_create_partial_posting(): void
    {
        $this->signIn('finance', 1);
        $id = $this->draft();
        $this->signInApi('finance');
        $lock = ['branch_id' => 1, 'locked_through' => '2026-12-19', 'reason' => 'QA', 'reconciliations_reviewed' => true];
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertUnprocessable();
        $this->post(self::PAGE.'/'.$id.'/discard', ['reason' => 'لم يتم القبض'])->assertRedirect();
        $this->postJson('/api/v1/fiscal-closings/lock-period', $lock)->assertCreated();
        $this->post(self::PAGE, $this->form())->assertSessionHasErrors('posting_date');
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1'])->assertSessionHasErrors('state');
        $newId = $this->draft(['received_on' => '2026-12-20']);
        app(JournalPostingService::class)->ensureBranchSetup(1, 'SAR');
        $this->post(self::PAGE.'/'.$newId.'/post', ['reviewed' => '1'])->assertSessionHasErrors('account');
        $this->assertDatabaseCount('account_moves', 0);
        DB::table('account_journals')->where('branch_id', 1)->update(['currency_code' => 'SDG']);
        $this->post(self::PAGE.'/'.$newId.'/post', ['reviewed' => '1'])->assertRedirect();
        $this->assertDatabaseCount('account_moves', 1);
    }

    public function test_branch_and_permission_isolation_and_private_evidence(): void
    {
        $this->signIn('finance', 4);
        $evidence = UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aU9sAAAAASUVORK5CYII='));
        $input = ['branch_id' => 4, 'currency_code' => 'SAR', 'evidence' => $evidence];
        $id = $this->draft($input);
        $this->get(self::PAGE.'/'.$id.'/evidence')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->signIn('accountant');
        $this->get(self::PAGE.'?branch_id=4')->assertOk()->assertDontSee('2400.15');
        $this->get(self::PAGE.'/'.$id)->assertNotFound();
        $this->get(self::PAGE.'/'.$id.'/evidence')->assertNotFound();
        $this->post(self::PAGE, $this->form($input))->assertForbidden();
        $this->signIn('finance');
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'branch_id' => 4])->assertForbidden();
        $this->post(self::PAGE, $this->form($input))->assertForbidden();
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('من قائمة الأفرع');
        $this->signIn('teacher');
        $this->get(self::PAGE)->assertForbidden();
        $this->get(self::PAGE.'/'.$id.'/evidence')->assertForbidden();
        $this->withSession(['admin_user_id' => null])->get(self::PAGE.'/'.$id.'/evidence')->assertRedirect('/admin/login');
        $this->signIn('accountant');
        DB::table('erp_roles')->where('code', 'accountant')->update(['permissions' => json_encode(['reports.view', 'invoices.view'])]);
        PermissionCatalog::clearCache();
        $this->get(self::PAGE)->assertForbidden();
        $this->get('/admin/reports')->assertOk()->assertDontSee('الإيرادات الأخرى المرحّلة');
    }

    public function test_operating_scope_and_amount_validation_and_currencies_kept_separate(): void
    {
        $this->signIn('finance', 1);
        $this->post(self::PAGE, $this->form(['category_id' => 9999]))->assertSessionHasErrors('category_id');
        $this->post(self::PAGE, $this->form(['operating_only' => '0']))->assertSessionHasErrors('operating_only');
        $this->post(self::PAGE, $this->form(['amount' => '1.001']))->assertSessionHasErrors('amount');
        $this->post(self::PAGE, $this->form(['amount' => '0']))->assertSessionHasErrors('amount');
        $fakePdf = UploadedFile::fake()->createWithContent('fake.pdf', '<html>invalid</html>');
        $upload = new UploadedFile($fakePdf->getPathname(), 'fake.pdf', 'application/pdf', null, true);
        $this->post(self::PAGE, $this->form(['evidence' => $upload]))->assertSessionHasErrors('evidence');
        $this->post(self::PAGE, $this->form(['currency_code' => 'SAR']))->assertSessionHasErrors('currency_code');
        $id = $this->draft(['amount' => '0.01']);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1'])->assertRedirect();
        $this->signIn('finance', 4);
        $id = $this->draft(['branch_id' => 4, 'currency_code' => 'SAR', 'amount' => '0.02']);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1'])->assertRedirect();
        $this->get('/admin/reports')->assertOk()->assertSee('0.02')->assertDontSee('0.01');
        $this->signIn('finance');
        $this->get('/admin/reports')->assertOk()->assertSee('0.01')->assertSee('0.02')->assertDontSee('0.03');
    }

    private function correction(array $changes = []): array
    {
        return array_replace([
            'kind' => 'cash_error', 'effective_on' => '2026-12-20', 'expected_correction' => 0,
            'reason' => 'ثبت أن السند قُيّد مرتين', 'request_key' => (string) Str::uuid(), 'correct_without_refund' => '1',
        ], $changes);
    }

    public function test_bank_reclassification_keeps_original_and_both_periods_accurate(): void
    {
        $this->signIn('accountant');
        $id = $this->bankDraft();
        $statement = $this->statement();
        $approver = $this->signIn('finance', 1);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1', 'statement_id' => $statement])->assertRedirect(self::PAGE.'/'.$id);
        $originalReceipt = DB::table('other_revenue_receipts')->find($id);
        $originalBank = DB::table('bank_statements')->find($statement);
        $originalMove = DB::table('account_moves')->find($originalReceipt->move_id);
        $dateLock = ['branch_id' => 1, 'locked_through' => '2026-12-19', 'reason' => 'QA', 'reconciliations_reviewed' => true];
        $this->signInApi('finance');
        $this->postJson('/api/v1/fiscal-closings/lock-period', $dateLock)->assertCreated();
        $url = self::PAGE.'/'.$id.'/correct';
        $change = $this->correction(['kind' => 'reclass', 'to_category_id' => 1, 'reason' => 'كان مقبوض كافتيريا وسجل إيجاراً']);
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('تصحيح تصنيف الإيراد')->assertDontSee('عكس قيد نقدي خاطئ');
        $this->post($url, array_replace($change, ['effective_on' => '2026-12-19']))->assertSessionHasErrors('posting_date');
        $this->post($url, $this->correction())->assertSessionHasErrors('kind');
        $this->post($url, $change)->assertRedirect(self::PAGE.'/'.$id);
        $this->post($url, $change)->assertRedirect(self::PAGE.'/'.$id);
        $this->post($url, array_replace($change, ['reason' => 'تغيير محتوى نفس الطلب']))->assertSessionHasErrors('request_key');
        $this->post($url, $this->correction(['kind' => 'reclass', 'to_category_id' => 3]))->assertSessionHasErrors('expected_correction');
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('التصنيف عند الإصدار')->assertSee('التصنيف بعد التصحيح')->assertSee('سجل التصحيحات');
        $this->assertEquals($originalReceipt, DB::table('other_revenue_receipts')->find($id));
        $this->assertEquals($originalBank, DB::table('bank_statements')->find($statement));
        $this->assertEquals($originalMove, DB::table('account_moves')->find($originalMove->id));
        $this->assertDatabaseCount('other_revenue_corrections', 1);
        $this->assertDatabaseHas('other_revenue_corrections', ['receipt_id' => $id, 'kind' => 'reclass', 'approved_by' => $approver,
            'from_category_id' => 2, 'to_category_id' => 1, 'amount_cents' => 850025, 'move_id' => null]);
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'other_revenue_reclassified')->count());
        $before = OtherRevenueService::totals(1, null, '2026-12-19')->keyBy('category_id');
        $this->assertSame([2], $before->keys()->all());
        $this->assertSame(850025, (int) $before[2]->amount_cents);
        $after = OtherRevenueService::totals(1, '2026-12-20', '2026-12-20')->keyBy('category_id');
        $this->assertSame(-850025, (int) $after[2]->adjustment_cents);
        $this->assertSame(850025, (int) $after[1]->adjustment_cents);
        $this->assertSame(0, (int) $after->sum('amount_cents'));
        $this->get(self::PAGE.'?from_date=2026-12-20')->assertOk()->assertSee('-8500.25')->assertSee('8500.25');
    }

    public function test_cash_bookkeeping_reversal_is_linked_exact_and_never_a_refund(): void
    {
        $this->signIn('accountant');
        $id = $this->draft(['amount' => '0.05']);
        $url = self::PAGE.'/'.$id.'/correct';
        $this->post($url, $this->correction())->assertForbidden();
        $actor = $this->signIn('finance', 1);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1'])->assertRedirect();
        $original = DB::table('other_revenue_receipts')->find($id);
        $move = DB::table('account_moves')->find($original->move_id);
        $lines = DB::table('account_move_lines')->where('move_id', $move->id)->get();
        $this->signIn('finance', 4);
        $this->post($url, $this->correction())->assertNotFound();
        $this->signIn('finance', 1);
        $this->post($url, $this->correction(['correct_without_refund' => '0']))->assertSessionHasErrors('correct_without_refund');
        $this->post($url, $this->correction(['kind' => 'refund']))->assertSessionHasErrors('kind');
        $this->post($url, $this->correction(['effective_on' => '2026-12-18']))->assertSessionHasErrors('effective_on');
        DB::table('account_move_lines')->where('id', $lines->first()->id)->update(['debit' => '0.04']);
        $this->post($url, $this->correction())->assertSessionHasErrors('account');
        DB::table('account_move_lines')->where('id', $lines->first()->id)->update(['debit' => $lines->first()->debit]);
        $entry = $this->correction();
        $this->post($url, $entry)->assertRedirect(self::PAGE.'/'.$id);
        $this->post($url, $entry)->assertRedirect(self::PAGE.'/'.$id);
        $correction = DB::table('other_revenue_corrections')->first();
        $this->post($url, $this->correction(['expected_correction' => $correction->id]))->assertSessionHasErrors('kind');
        $this->post(self::PAGE, $this->form(['reference_no' => $original->reference_no]))->assertSessionHasErrors('reference_no');
        $this->assertEquals($original, DB::table('other_revenue_receipts')->find($id));
        $this->assertEquals($move, DB::table('account_moves')->find($move->id));
        $this->assertEquals($lines, DB::table('account_move_lines')->where('move_id', $move->id)->get());
        $this->assertDatabaseHas('other_revenue_corrections', ['receipt_id' => $id, 'reversal_receipt_id' => $id, 'kind' => 'cash_error', 'approved_by' => $actor]);
        $this->assertDatabaseHas('account_moves', ['id' => $correction->move_id, 'ref' => 'REV-'.$original->receipt_number, 'reversed_entry_id' => $move->id, 'date' => '2026-12-20']);
        foreach ($lines as $line) {
            $this->assertDatabaseHas('account_move_lines', ['move_id' => $correction->move_id, 'account_id' => $line->account_id,
                'debit' => $line->credit, 'credit' => $line->debit]);
        }
        $this->assertDatabaseCount('account_moves', 2);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_statements', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'other_revenue_cash_error_reversed')->count());
        $total = OtherRevenueService::totals(1)->first();
        $this->assertSame(-5, (int) $total->adjustment_cents);
        $this->assertSame(5, (int) $total->gross_cents);
        $this->assertSame(0, (int) $total->amount_cents);
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('معكوس محاسبياً')->assertSee('ولا يثبت ردّ أي مبلغ')->assertDontSee('طباعة السند');
        $this->get(self::PAGE)->assertOk()->assertSee('-0.05')->assertSee('معكوس محاسبياً');
        $this->get(self::PAGE.'?state=posted')->assertOk()->assertDontSee($original->receipt_number);
        $this->get(self::PAGE.'?state=reversed')->assertOk()->assertSee($original->receipt_number);
        $this->post(self::PAGE.'/'.$id.'/post', ['reviewed' => '1'])->assertSessionHasErrors('state');
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aU9sAAAAASUVORK5CYII='));
    }

    public function test_institution_controls_its_catalog_and_archival_preserves_historical_labels(): void
    {
        $url = self::PAGE.'/categories';
        $category = ['name' => '  فعاليات   أحياء  ', 'revenue_type' => 'external'];
        $this->signIn('accountant');
        $this->get($url)->assertForbidden();
        $this->post($url, $category)->assertForbidden();
        $this->signIn('finance', 1);
        $this->get($url)->assertOk()->assertSee('تصنيفات المؤسسة');
        $this->post($url, ['name' => 'اسم غير مكتمل'])->assertSessionHasErrors('revenue_type');
        $this->post($url, $category)->assertRedirect($url);
        $this->post($url, ['name' => 'فعاليات أحياء', 'revenue_type' => 'ordinary'])->assertSessionHasErrors('name');
        $id = (int) DB::table('other_revenue_categories')->where('name', 'فعاليات أحياء')->value('id');
        $this->assertDatabaseHas('other_revenue_categories', ['id' => $id, 'is_external' => true, 'is_active' => true]);
        $this->signIn('accountant');
        $draft = $this->draft(['category_id' => $id, 'document_reference' => 'AGMT-004', 'evidence' => $this->proof()]);
        $this->post($url.'/'.$id.'/status', ['status' => 'archived'])->assertForbidden();
        $this->signIn('finance', 1);
        $this->post($url.'/'.$id.'/status', ['status' => 'archived'])->assertRedirect($url);
        $this->get(self::PAGE)->assertOk()->assertDontSee('فعاليات أحياء (طرف خارجي)')->assertSee('فعاليات أحياء');
        $this->post(self::PAGE, $this->form(['category_id' => $id, 'document_reference' => 'AGMT-004', 'evidence' => $this->proof(), 'reference_no' => 'NEW-AFTER-ARCHIVE']))->assertSessionHasErrors('category_id');
        $this->post(self::PAGE.'/'.$draft.'/post', ['reviewed' => '1'])->assertRedirect(self::PAGE.'/'.$draft);
        $this->post($url.'/'.$id.'/status', ['status' => 'active'])->assertRedirect($url);
        $this->get(self::PAGE)->assertOk()->assertSee('فعاليات أحياء (طرف خارجي)');
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $id, 'action' => 'other_revenue_category_archived']);
    }

    public function test_external_document_and_distinct_approver_are_enforced_at_posting(): void
    {
        $this->signIn('finance', 1);
        $this->post(self::PAGE.'/categories', ['name' => 'عطاء مكتبة المدرسة', 'revenue_type' => 'external'])->assertRedirect();
        $external = (int) DB::table('other_revenue_categories')->where('is_external', true)->value('id');
        $this->post(self::PAGE, $this->form(['category_id' => $external]))->assertSessionHasErrors(['document_reference', 'evidence']);
        $this->post(self::PAGE, $this->form(['category_id' => $external, 'evidence' => $this->proof()]))->assertSessionHasErrors('document_reference');
        $this->post(self::PAGE, $this->form(['category_id' => $external, 'document_reference' => 'AGR-01']))->assertSessionHasErrors('evidence');
        $id = $this->draft(['category_id' => $external, 'document_reference' => 'AGR-01', 'evidence' => $this->proof()]);
        $ordinary = $this->draft(['reference_no' => 'CASH-002']);
        $second = $this->draft(['category_id' => $external, 'document_reference' => 'AGR-01', 'evidence' => $this->proof(), 'reference_no' => 'CASH-003']);
        $this->assertNotSame($id, $second);
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('مسؤول مالي غير الشخص الذي أعدّها')->assertSee('AGR-01')->assertDontSee('اعتماد وترحيل السند');
        $post = self::PAGE.'/'.$id.'/post';
        $this->post($post, ['reviewed' => '1', 'created_by' => 999, 'is_external' => 0])->assertSessionHasErrors('approver');
        $this->assertDatabaseCount('account_moves', 0);
        $this->post(self::PAGE.'/'.$ordinary.'/post', ['reviewed' => '1'])->assertRedirect(self::PAGE.'/'.$ordinary);
        $this->post(self::PAGE.'/'.$ordinary.'/correct', $this->correction(['kind' => 'reclass', 'to_category_id' => $external]))->assertSessionHasErrors('to_category_id');
        $this->assertDatabaseCount('other_revenue_corrections', 0);

        $this->signIn('admin', 1);
        $evidence = (array) DB::table('other_revenue_evidence')->where('receipt_id', $id)->first();
        DB::table('other_revenue_evidence')->where('receipt_id', $id)->delete();
        $this->post($post, ['reviewed' => '1'])->assertSessionHasErrors('evidence');
        DB::table('other_revenue_evidence')->insert($evidence);
        DB::table('other_revenue_receipts')->where('id', $id)->update(['document_reference' => null]);
        $this->post($post, ['reviewed' => '1'])->assertSessionHasErrors('document_reference');
        DB::table('other_revenue_receipts')->where('id', $id)->update(['document_reference' => 'AGR-01']);
        $this->get(self::PAGE.'/'.$id)->assertOk()->assertSee('اعتماد وترحيل السند')->assertSee('تنزيل المستند المؤيد');
        $this->post($post, ['reviewed' => '1'])->assertRedirect(self::PAGE.'/'.$id);
        $this->assertDatabaseCount('account_moves', 2);
        $receipt = DB::table('other_revenue_receipts')->find($id);
        $this->assertNotSame($receipt->posted_by, $receipt->created_by);
        $this->assertSame('posted', $receipt->state);
        $this->get('/admin/reports')->assertOk()->assertSee('عطاء مكتبة المدرسة')->assertDontSee('AGR-01');
    }
}
