<?php

namespace Tests\Feature;

use App\Services\Accounting\JournalPostingService;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ConfirmedBankPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function setupInvoice(): int
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant@madar.edu');

        return $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
    }

    private function signIn(string $email): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123'])->assertOk()->json('token');
        $this->withToken($token);
    }

    private function record(int $invoice, mixed $amount, string $ref = 'TX-01')
    {
        return $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => $amount, 'payment_channel' => 'bankak', 'reference_no' => $ref,
        ]);
    }

    private function import(mixed $amount, string $ref = 'TX-01', string $account = 'MAIN-SDG', string $currency = 'SDG')
    {
        return $this->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => $account, 'currency_code' => $currency,
            'entries' => [['reference_no' => $ref, 'amount' => $amount, 'transaction_date' => now()->toDateString()]],
        ]);
    }

    public static function orderAndAmount(): array
    {
        return [
            'statement then payment' => [true, '1200.00', '1250.00'],
            'payment then statement' => [false, '1200.00', '1250.00'],
            'exactly one cent off' => [false, '29500.14', '29500.15'],
        ];
    }

    #[DataProvider('orderAndAmount')]
    public function test_unequal_amounts_never_post_in_either_order(bool $statementFirst, string $statementAmount, string $paymentAmount): void
    {
        $invoice = $this->setupInvoice();
        if ($statementFirst) {
            $this->import($statementAmount)->assertCreated()->assertJsonPath('summary.unmatched', 1);
        }
        $draft = $this->record($invoice, $paymentAmount)->assertCreated()->json('pending_payment_id');
        if (! $statementFirst) {
            $this->import($statementAmount)->assertCreated()->assertJsonPath('summary.amount_mismatch', 1);
        }
        $statement = DB::table('bank_statements')->value('id');
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('data.0.match_status', 'amount_mismatch');
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])
            ->assertUnprocessable()->assertJsonPath('match_status', 'review');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $this->assertDatabaseCount('account_moves', 1); // Invoice issuance only.
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'unpaid', 'paid_amount' => 0]);
    }

    public function test_exact_cents_only_reach_invoice_reports_receipt_and_bank_ledger_after_confirmation(): void
    {
        $invoice = $this->setupInvoice();
        $this->import('29500.15')->assertCreated();
        $draft = $this->record($invoice, '29500.15')->assertCreated()->assertJsonPath('status', 'pending_match')->json('pending_payment_id');
        $statement = DB::table('bank_statements')->value('id');
        $this->getJson('/api/v1/reports/overview')->assertOk()->assertJsonPath('sections.financial.total_collected', 0)
            ->assertJsonCount(0, 'sections.financial.payments_by_channel');
        $this->assertDatabaseCount('payments', 0);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement + 1])->assertUnprocessable();
        $receipt = $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])
            ->assertOk()->assertJsonPath('invoice_status', 'partial')->json('receipt_number');
        $this->assertDatabaseHas('payments', ['invoice_id' => $invoice, 'receipt_number' => $receipt, 'amount' => 29500.15]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 29500.15]);
        $move = DB::table('account_moves')->where('ref', $receipt)->value('id');
        $this->assertNotNull($move);
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'move_id' => $move, 'transaction_date' => now()->toDateString()]);
        $bank = DB::table('account_accounts')->where('branch_id', 1)->where('code', '1020')->value('id');
        $receivable = DB::table('account_accounts')->where('branch_id', 1)->where('code', '1200')->value('id');
        $this->assertDatabaseHas('account_move_lines', ['move_id' => $move, 'account_id' => $bank, 'debit' => 29500.15, 'credit' => 0]);
        $this->assertDatabaseHas('account_move_lines', ['move_id' => $move, 'account_id' => $receivable, 'debit' => 0, 'credit' => 29500.15]);
        $this->getJson('/api/v1/reports/overview')->assertOk()->assertJsonPath('sections.financial.total_collected', 29500.15)
            ->assertJsonPath('sections.financial.payments_by_channel.0.tx_count', 1);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        $this->import('29500.15')->assertCreated()->assertJsonPath('summary.repeated', 1)->assertJsonPath('summary.matched', 0);
        $this->assertDatabaseCount('bank_statements', 1);
        $this->assertDatabaseCount('bank_reconciliation_matches', 1);
        $this->assertDatabaseCount('account_moves', 2);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_duplicate_statement_in_same_batch_is_idempotent_and_does_not_post(): void
    {
        $invoice = $this->setupInvoice();
        $draft = $this->record($invoice, '1200.50')->assertCreated()->json('pending_payment_id');
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('pending_payments.0.id', $draft);
        $entry = ['reference_no' => 'TX-01', 'amount' => '1200.50', 'transaction_date' => now()->toDateString()];
        $this->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => 'MAIN-SDG', 'currency_code' => 'SDG',
            'entries' => [$entry, $entry],
        ])->assertCreated()->assertJsonPath('summary.repeated', 1)->assertJsonPath('summary.matched', 0);
        $this->assertDatabaseCount('bank_statements', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_reused_reference_across_two_bank_accounts_is_not_a_candidate(): void
    {
        $invoice = $this->setupInvoice();
        $draft = $this->record($invoice, '1200.5')->assertCreated()->json('pending_payment_id');
        $this->import('1200.50')->assertCreated()->assertJsonPath('summary.ready', 1);
        $this->import('1200.50', account: 'OTHER-SDG')->assertCreated()->assertJsonPath('summary.review', 1);
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('summary.ready', 0)->assertJsonPath('summary.review', 2);
        $statement = DB::table('bank_statements')->where('bank_account_ref', 'MAIN-SDG')->value('id');
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_wrong_currency_wrong_branch_and_legacy_evidence_do_not_post(): void
    {
        $invoice = $this->setupInvoice();
        $draft = $this->record($invoice, '1200.50')->assertCreated()->json('pending_payment_id');
        $this->import('1200.50', currency: 'USD')->assertCreated()->assertJsonPath('summary.review', 1);
        $statement = DB::table('bank_statements')->value('id');
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        DB::table('bank_statements')->where('id', $statement)->update(['branch_id' => 2, 'currency_code' => 'SDG']);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        DB::table('bank_statements')->where('id', $statement)->update(['branch_id' => 1, 'currency_code' => null, 'match_status' => 'matched']);
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('summary.matched', 0)->assertJsonPath('summary.review', 1);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_closed_invoice_malformed_money_and_missing_reference_are_rejected(): void
    {
        $invoice = $this->setupInvoice();
        foreach (['120.005', '1e3', '10000000000.00', true, '-1', '0.00'] as $amount) {
            $this->record($invoice, $amount)->assertUnprocessable();
            $this->import($amount)->assertUnprocessable();
        }
        $this->record($invoice, '1.00', '   ')->assertUnprocessable();
        $draft = $this->record($invoice, '1200.50')->assertCreated()->json('pending_payment_id');
        $this->import('1200.5')->assertCreated()->assertJsonPath('summary.ready', 1);
        DB::table('invoices')->where('id', $invoice)->update(['state' => 'cancel']);
        $this->record($invoice, '1.00', 'TX-AFTER')->assertUnprocessable();
        $statement = DB::table('bank_statements')->value('id');
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        $this->signIn('guardian@madar.edu');
        $this->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'amount' => '1.00', 'reference_no' => 'TX-GUARDIAN',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('payment_notices', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_second_invoice_cannot_claim_same_pending_reference_and_approved_notice_cannot_be_rejected(): void
    {
        $first = $this->setupInvoice();
        $student = (array) DB::table('students')->find(1);
        unset($student['id']);
        $student['academic_code'] = 'STU-SECOND-BANK-TEST';
        $second = $this->postJson('/api/v1/invoices', ['student_id' => DB::table('students')->insertGetId($student)])->assertCreated()->json('id');
        $this->signIn('guardian@madar.edu');
        $notice = $this->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $first, 'amount' => '7.10', 'reference_no' => 'TX-01',
        ])->assertCreated()->json('id');
        $this->signIn('accountant@madar.edu');
        $this->record($second, '7.10')->assertUnprocessable();
        $this->import('7.1')->assertCreated()->assertJsonPath('summary.ready', 1);
        $statement = DB::table('bank_statements')->value('id');
        $this->getJson('/api/v1/payment-notices')->assertJsonPath('data.0.statement_candidate.id', $statement);
        $this->postJson("/api/v1/payment-notices/{$notice}/approve", ['statement_id' => $statement])->assertOk();
        $this->postJson("/api/v1/payment-notices/{$notice}/reject")->assertUnprocessable();
        $this->assertDatabaseHas('invoices', ['id' => $first, 'paid_amount' => 7.10]);
        $this->assertDatabaseHas('invoices', ['id' => $second, 'paid_amount' => 0]);
        $this->signIn('guardian@madar.edu');
        $this->getJson('/api/v1/portal/overview')->assertJsonPath('payment_notices.0.match_confirmed', true);
    }

    public function test_installments_of_400_and_600_post_two_receipts_and_no_more(): void
    {
        $invoice = $this->setupInvoice();
        DB::table('invoices')->where('id', $invoice)->update(['gross_amount' => 1000, 'net_amount' => 1000]);
        $excess = $this->record($invoice, '1000.01', 'TX-EXCESS')->assertCreated()->json('pending_payment_id');
        $this->import('1000.01', 'TX-EXCESS')->assertCreated()->assertJsonPath('summary.review', 1);
        $statement = DB::table('bank_statements')->where('reference_no', 'TX-EXCESS')->value('id');
        $this->postJson("/api/v1/bank-payments/{$excess}/confirm", ['statement_id' => $statement])->assertUnprocessable();
        foreach ([['400.00', 'partial'], ['600.00', 'paid']] as $i => [$amount, $status]) {
            $ref = 'INSTALLMENT-'.$i;
            $this->import($amount, $ref)->assertCreated();
            $draft = $this->record($invoice, $amount, $ref)->assertCreated()->json('pending_payment_id');
            $statement = DB::table('bank_statements')->where('reference_no', $ref)->value('id');
            $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])
                ->assertOk()->assertJsonPath('invoice_status', $status);
        }
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('bank_reconciliation_matches', 2);
        $this->assertDatabaseCount('account_moves', 3);
        $this->record($invoice, '0.01', 'ONE-MORE')->assertUnprocessable();
    }

    public function test_ledger_failure_rolls_back_collection_and_statement_confirmation(): void
    {
        $invoice = $this->setupInvoice();
        $draft = $this->record($invoice, '1200.50')->assertCreated()->json('pending_payment_id');
        $this->import('1200.50')->assertCreated();
        $statement = DB::table('bank_statements')->value('id');
        $this->mock(JournalPostingService::class, fn (MockInterface $mock) => $mock->shouldReceive('postPaymentMove')->once()->andThrow(new RuntimeException('Synthetic ledger failure')));
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertServerError();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'confirmed_at' => null, 'move_id' => null]);
        $this->assertDatabaseHas('pending_bank_payments', ['id' => $draft, 'payment_id' => null]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 0]);
    }
}
