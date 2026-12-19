<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ManualPaymentNoticeConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(["app.key" => "base64:".base64_encode(str_repeat("t", 32))]);
    }

    private function signIn(string $actor, ?int $branch = 1): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => "{$actor}@madar.edu", 'password' => 'password123'])
            ->assertOk()->json('token'));
        if ($branch === null) {
            $this->withoutHeader('X-Branch-Id');
        } else {
            $this->withHeader('X-Branch-Id', (string) $branch);
        }
    }

    private function notice(array $extras = [], string $amount = '1250000.00'): array
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->signIn('guardian');
        $notice = $this->postJson('/api/v1/portal/payment-notices', $extras + [
            'invoice_id' => $invoice, 'reference_no' => 'MANUAL-01', 'amount' => $amount,
        ])->assertCreated()->json('id');

        return [$invoice, $notice];
    }

    private function accountEvidence(): array
    {
        return ['evidence_source' => 'branch_account', 'bank_account_ref' => 'MAIN-SDG', 'reason' => 'Verified the actual credit in the branch account'];
    }

    private function import(string $amount = '1250000.00', string $account = 'MAIN-SDG', string $currency = 'SDG'): int
    {
        $this->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => $account, 'currency_code' => $currency,
            'entries' => [['reference_no' => 'MANUAL-01', 'amount' => $amount, 'transaction_date' => '2026-12-18']],
        ])->assertCreated();

        return DB::table('bank_statements')->latest('id')->value('id');
    }

    public function test_verified_receipt_posts_once_and_later_statement_links_to_existing_voucher(): void
    {
        Storage::fake('local');
        [$invoice, $notice] = $this->notice(['receipt_image_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+ZkAAAAASUVORK5CYII=']);
        $this->signIn('finance');
        $this->getJson("/api/v1/payment-notices/{$notice}/receipt")->assertOk();
        $confirm = "/api/v1/payment-notices/{$notice}/confirm-manually";
        $data = ['evidence_source' => 'receipt_image', 'reason' => 'Verified attached receipt against invoice and reference'];
        $payment = $this->postJson($confirm, $data)->assertOk()->assertJsonPath('match_status', 'manual_pending_statement')
            ->assertJsonPath('invoice_status', 'paid')->json('payment_id');
        $this->postJson($confirm, $data)->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('account_moves', 2);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 1250000, 'status' => 'paid']);
        $this->assertDatabaseHas('payment_notices', ['id' => $notice, 'manual_payment_id' => $payment, 'manual_evidence_source' => 'receipt_image']);
        $audit = DB::table('audit_logs')->where('action', 'bank_payment_manually_confirmed')->where('entity_id', $payment)->sole();
        $this->assertEquals($data['reason'], json_decode($audit->payload, true)['reason']);
        $this->assertTrue($audit->user_id > 0);
        $this->getJson('/api/v1/reports/overview')->assertOk()->assertJsonPath('sections.financial.total_collected', 1250000)
            ->assertJsonPath('sections.financial.reconciliations.manual_awaiting_statement', 1);
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonPath('payment_notices.0.manually_confirmed', true)
            ->assertJsonPath('payment_notices.0.match_confirmed', false)->assertJsonMissingPath('payment_notices.0.manual_account_ref');

        $this->signIn('accountant');
        $statement = $this->import();
        $this->getJson('/api/v1/bank-reconciliations')->assertOk()->assertJsonPath('data.0.match_status', 'manual_link_ready')
            ->assertJsonPath('data.0.manual_candidate_payment_id', $payment);
        $this->import();
        $this->assertDatabaseCount('bank_statements', 1);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $link = "/api/v1/bank-reconciliations/{$statement}/link-payment";
        $this->postJson($link, ['payment_id' => $payment + 1])->assertUnprocessable();
        $this->postJson($link, ['payment_id' => $payment])->assertOk()->assertJsonPath('match_status', 'matched');
        $this->postJson($link, ['payment_id' => $payment])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('account_moves', 2);
        $this->assertDatabaseCount('bank_reconciliation_matches', 1);
        $this->assertDatabaseHas('bank_reconciliation_matches', ['bank_statement_id' => $statement, 'payment_id' => $payment, 'payment_notice_id' => $notice]);
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonPath('payment_notices.0.manually_confirmed', true)
            ->assertJsonPath('payment_notices.0.match_confirmed', true);
    }

    public function test_missing_image_requires_branch_account_evidence_and_finance_role_in_both_surfaces(): void
    {
        [, $notice] = $this->notice();
        $confirm = "/api/v1/payment-notices/{$notice}/confirm-manually";
        $web = "/admin/payment-notices/{$notice}/confirm-manually";
        $evidence = $this->accountEvidence();
        $this->postJson($confirm, $evidence)->assertForbidden();
        $this->signIn('accountant');
        $this->postJson($confirm, $evidence)->assertForbidden();
        $accountant = DB::table('users')->where('email', 'accountant@madar.edu')->value('id');
        $this->withSession(['admin_user_id' => $accountant])->post($web, $evidence)->assertForbidden();
        $this->signIn('finance');
        $this->postJson($confirm, ['reason' => $evidence['reason']])->assertUnprocessable()->assertJsonValidationErrors('evidence_source');
        $this->postJson($confirm, ['evidence_source' => 'receipt_image', 'reason' => $evidence['reason']])->assertUnprocessable();
        $this->postJson($confirm, array_diff_key($evidence, ['bank_account_ref' => true]))->assertUnprocessable()->assertJsonValidationErrors('bank_account_ref');
        $this->assertDatabaseCount('payments', 0);
        $finance = DB::table('users')->where('email', 'finance@madar.edu')->value('id');
        $this->withSession(['admin_user_id' => $finance, 'admin_branch_id' => 1])->get('/admin/finance')->assertOk()->assertSee('تأكيد التحصيل يدوياً');
        $this->post($web, $evidence)->assertRedirect('/admin/finance')->assertSessionHas('status_msg');
        $this->assertDatabaseHas('payment_notices', ['id' => $notice, 'status' => 'approved', 'manual_account_ref' => 'MAIN-SDG']);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_mismatched_or_conflicting_imports_never_link(): void
    {
        [, $notice] = $this->notice();
        $this->signIn('finance');
        $this->postJson("/api/v1/payment-notices/{$notice}/confirm-manually", $this->accountEvidence())->assertOk();
        $payment = DB::table('payments')->sole()->id;
        foreach ([['1250000.00', 'WRONG', 'SDG'], ['1250000.01', 'MAIN-SDG', 'SDG'], ['1250000.00', 'MAIN-SDG', 'USD'], ['1250000.00', 'MAIN-SDG', 'SDG']] as $evidence) {
            $statement = $this->import(...$evidence);
            $this->postJson("/api/v1/bank-reconciliations/{$statement}/link-payment", ['payment_id' => $payment])->assertUnprocessable();
        }
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
    }

    public function test_branch_selection_and_scope_cover_queues_import_approval_linking_and_legacy_review(): void
    {
        [$invoice, $notice] = $this->notice();
        $student = (array) DB::table('students')->find(1);
        unset($student['id']);
        $studentTwo = DB::table('students')->insertGetId(array_replace($student, ['branch_id' => 2, 'academic_code' => 'BRANCH-2-FIXTURE']));
        $this->signIn('finance', null);
        $this->getJson('/api/v1/payment-notices')->assertUnprocessable();
        $this->getJson('/api/v1/bank-reconciliations')->assertUnprocessable();
        $this->postJson("/api/v1/payment-notices/{$notice}/confirm-manually", $this->accountEvidence())->assertUnprocessable();
        $fee = (array) DB::table('fee_structures')->where('branch_id', 1)->where('grade_level', $student['grade_level'])->first();
        unset($fee['id']);
        DB::table('fee_structures')->insert(array_replace($fee, ['branch_id' => 2]));
        $invoiceTwo = $this->postJson('/api/v1/invoices', ['student_id' => $studentTwo])->assertCreated()->json('id');
        $noticeTwoData = (array) DB::table('payment_notices')->find($notice);
        unset($noticeTwoData['id']);
        $noticeTwo = DB::table('payment_notices')->insertGetId(array_replace($noticeTwoData, [
            'branch_id' => 2, 'invoice_id' => $invoiceTwo, 'reference_no' => 'DEMO-BRANCH-TWO',
        ]));
        $this->postJson("/api/v1/payment-notices/{$noticeTwo}/confirm-manually", $this->accountEvidence() + ['branch_id' => 1])->assertForbidden();
        $paymentTwo = $this->postJson("/api/v1/payment-notices/{$noticeTwo}/confirm-manually", $this->accountEvidence() + ['branch_id' => 2])
            ->assertOk()->json('payment_id');
        $statementTwo = DB::table('bank_statements')->insertGetId(['branch_id' => 2, 'bank_name' => 'Bankak', 'bank_account_ref' => 'MAIN-SDG',
            'currency_code' => 'SDG', 'reference_no' => 'DEMO-BRANCH-TWO', 'amount' => 1250000, 'transaction_date' => now()->toDateString()]);
        $this->getJson('/api/v1/bank-reconciliations?branch_id=2')->assertOk()->assertJsonPath('data.0.manual_candidate_payment_id', $paymentTwo);
        $this->postJson("/api/v1/bank-review/statements/{$statementTwo}/exclude", ['branch_id' => 1, 'reason' => 'Wrong scoped branch'])->assertForbidden();

        $this->signIn('accountant', null);
        $this->getJson('/api/v1/payment-notices')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $notice);
        $this->getJson('/api/v1/payment-notices?branch_id=2')->assertForbidden();
        $this->getJson('/api/v1/bank-reconciliations')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/bank-reconciliations/import', ['branch_id' => 2])->assertForbidden();
        $this->postJson("/api/v1/payment-notices/{$noticeTwo}/approve", ['statement_id' => $statementTwo])->assertForbidden();
        $this->postJson("/api/v1/payment-notices/{$noticeTwo}/confirm-manually", $this->accountEvidence())->assertForbidden();
        $this->postJson("/api/v1/bank-reconciliations/{$statementTwo}/link-payment", ['payment_id' => $paymentTwo])->assertForbidden();
        $this->postJson("/api/v1/bank-review/statements/{$statementTwo}/exclude", ['reason' => 'Unprivileged branch'])->assertForbidden();
        $accountant = DB::table('users')->where('email', 'accountant@madar.edu')->value('id');
        DB::table('users')->where('id', $accountant)->update(['branch_id' => null]);
        $this->getJson('/api/v1/payment-notices?branch_id=2')->assertForbidden();
        $this->getJson('/api/v1/bank-reconciliations')->assertForbidden();
        $this->withSession(['admin_user_id' => $accountant, 'admin_branch_id' => 2])->get('/admin/finance')->assertOk()->assertDontSee('DEMO-BRANCH-TWO');
        $this->post("/admin/bank-reconciliations/{$statementTwo}/link-payment", ['payment_id' => $paymentTwo])->assertForbidden();
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 0]);
    }

    public function test_manual_confirmation_cannot_bypass_existing_statement_and_honors_period_lock(): void
    {
        [$invoice, $notice] = $this->notice();
        $this->signIn('finance');
        $statement = $this->import('1250000.01');
        $confirm = "/api/v1/payment-notices/{$notice}/confirm-manually";
        $this->postJson($confirm, $this->accountEvidence())->assertUnprocessable();
        $this->postJson("/api/v1/bank-review/statements/{$statement}/exclude", ['reason' => 'Confirmed unrelated synthetic row'])->assertOk();
        DB::table('financial_period_locks')->insert(['branch_id' => 1, 'locked_through' => now()->toDateString(), 'approved_by' => 1, 'reason' => 'Synthetic lock', 'created_at' => now()]);
        $this->postJson($confirm, $this->accountEvidence())->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('payment_notices', ['id' => $notice, 'status' => 'pending']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 0]);
    }
}
