<?php

namespace Tests\Feature;

use App\Services\Accounting\JournalPostingService;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FinanceCreditAndPeriodLockTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role = 'finance'): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'email' => "$role@madar.edu", 'password' => 'password123',
        ])->assertOk()->json('token'));
        $this->withHeader('X-Branch-Id', '1');
    }

    private function invoice(): int
    {
        return $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
    }

    private function additionalFee(string $amount, string $year = '2026-2027'): int
    {
        $number = 'EXF-LEGACY-'.Str::random(12);
        $move = app(JournalPostingService::class)->postInvoiceMove(1, $amount, now()->toDateString(), 'SDG', $number, 1);
        $data = ['amount' => $amount, 'academic_year' => $year, 'currency_code' => 'SDG', 'reason' => 'Verified additional fee', 'request_key' => (string) Str::uuid()];
        $id = DB::table('invoices')->insertGetId([
            'branch_id' => 1, 'student_id' => 1, 'invoice_number' => $number, 'academic_year' => $year,
            'gross_amount' => $amount, 'net_amount' => $amount, 'discount_amount' => 0, 'paid_amount' => 0,
            'currency_code' => 'SDG', 'status' => 'unpaid', 'state' => 'posted', 'move_id' => $move,
            'billing_kind' => 'additional_fee', 'billing_reason' => $data['reason'], 'billing_request_key' => $data['request_key'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/students/1/additional-fee-invoices', $data)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/students/1/additional-fee-invoices', array_replace($data, ['request_key' => (string) Str::uuid()]))->assertUnprocessable();
        return $id;
    }

    private function assertMoveLine(int $move, string $code, float $debit, float $credit): void
    {
        $account = DB::table('account_accounts')->where('branch_id', 1)->where('code', $code)->value('id');
        $this->assertNotNull($account);
        $this->assertDatabaseHas('account_move_lines', ['move_id' => $move, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit]);
    }

    public function test_excess_becomes_liability_only_on_confirmation_then_applies_to_extra_fee_and_next_year(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login();
        $invoice = $this->invoice();
        $draft = $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => '1250050.15', 'payment_channel' => 'bankak', 'reference_no' => 'CREDIT-001',
        ])->assertCreated()->json('pending_payment_id');
        $this->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => 'EX-SDG', 'currency_code' => 'SDG',
            'entries' => [['reference_no' => 'CREDIT-001', 'amount' => '1250050.15', 'transaction_date' => now()->toDateString()]],
        ])->assertCreated()->assertJsonPath('summary.ready', 1);
        $statement = DB::table('bank_statements')->value('id');
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('data.0.candidate_student_credit', '50.15');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('student_credit_entries', 0);
        foreach ([[], ['expected_student_credit' => '50.14']] as $consent) {
            $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement] + $consent)->assertUnprocessable();
        }
        $payment = $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement, 'expected_student_credit' => '50.15'])
            ->assertOk()->assertJsonPath('student_credit_amount', '50.15')->json('payment_id');
        $this->assertDatabaseHas('payments', ['id' => $payment, 'amount' => 1250050.15, 'applied_amount' => 1250000]);
        $credit = DB::table('student_credit_entries')->first();
        $this->assertEquals(50.15, $credit->available_amount);
        $this->assertMoveLine($credit->move_id, '1020', 1250050.15, 0);
        $this->assertMoveLine($credit->move_id, '1200', 0, 1250000);
        $this->assertMoveLine($credit->move_id, '2300', 0, 50.15);

        $this->postJson("/api/v1/invoices/{$invoice}/annual-items", [
            'label' => 'Books', 'amount' => '2.35', 'request_key' => (string) Str::uuid(), 'reason' => 'Verified annual addition',
        ])->assertCreated();
        $extra = $this->additionalFee('20.10');
        $this->assertDatabaseHas('invoices', ['id' => $extra, 'billing_kind' => 'additional_fee', 'paid_amount' => 0]);
        $this->postJson("/api/v1/student-credits/{$credit->id}/allocate", [
            'invoice_id' => $invoice, 'amount' => '1.00', 'request_key' => (string) Str::uuid(), 'reason' => 'Wrong year',
        ])->assertUnprocessable();
        $allocation = ['invoice_id' => $extra, 'amount' => '20.10', 'request_key' => (string) Str::uuid(), 'reason' => 'Selected fee'];
        $move = $this->postJson("/api/v1/student-credits/{$credit->id}/allocate", $allocation)->assertCreated()->json('data.move_id');
        $this->postJson("/api/v1/student-credits/{$credit->id}/allocate", $allocation)->assertOk();
        $this->assertDatabaseHas('invoices', ['id' => $extra, 'paid_amount' => 20.10, 'status' => 'paid']);
        $this->assertMoveLine($move, '2300', 20.10, 0);
        $this->assertMoveLine($move, '1200', 0, 20.10);

        $existingFee = DB::table('fee_structures')->where('branch_id', 1)->first();
        $newFee = (array) $existingFee;
        unset($newFee['id']);
        $newFee['academic_year'] = '2027-2028';
        $feeId = DB::table('fee_structures')->insertGetId($newFee);
        $nextYear = $this->postJson('/api/v1/invoices', ['student_id' => 1, 'academic_year' => '2027-2028', 'fee_structure_id' => $feeId])->assertCreated()->json('id');
        $this->postJson("/api/v1/student-credits/{$credit->id}/allocate", [
            'invoice_id' => $nextYear, 'amount' => '30.05', 'request_key' => (string) Str::uuid(), 'reason' => 'Selected next-year invoice',
        ])->assertCreated();
        $this->assertDatabaseHas('student_credit_entries', ['id' => $credit->id, 'available_amount' => 0]);
        $this->assertDatabaseHas('invoices', ['id' => $nextYear, 'paid_amount' => 30.05]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('student_credit_allocations', 2);
        $this->getJson('/api/v1/reports/overview?branch_id=1')->assertOk()
            ->assertJsonPath('sections.financial.payments_by_channel.0.total', 1250050.15)
            ->assertJsonPath('sections.financial.student_credit_available_by_currency.0.unallocated_credit', 0);
    }

    public function test_partial_note_keeps_unpaid_invoice_open_and_paid_note_creates_no_cash_refund(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login();
        $unpaid = $this->invoice();
        $original = DB::table('invoices')->where('id', $unpaid)->value('move_id');
        $input = ['amount' => '100.15', 'request_key' => (string) Str::uuid(), 'reason' => 'Partial invoice correction'];
        $this->login('accountant');
        $this->postJson("/api/v1/invoices/{$unpaid}/credit-note", $input)->assertForbidden();
        $this->login();
        $move = $this->postJson("/api/v1/invoices/{$unpaid}/credit-note", $input)->assertCreated()->json('data.move_id');
        $this->postJson("/api/v1/invoices/{$unpaid}/credit-note", $input)->assertOk();
        $this->postJson("/api/v1/invoices/{$unpaid}/credit-note", array_replace($input, ['amount' => '100.16']))->assertUnprocessable();
        $this->assertDatabaseHas('invoices', ['id' => $unpaid, 'net_amount' => 1249899.85, 'state' => 'posted', 'status' => 'unpaid']);
        $this->assertDatabaseHas('account_moves', ['id' => $move, 'reversed_entry_id' => $original, 'move_type' => 'out_refund']);
        $this->assertMoveLine($move, '4000', 100.15, 0);
        $this->assertMoveLine($move, '1200', 0, 100.15);
        $this->assertDatabaseCount('student_credit_entries', 0);

        $paid = $this->additionalFee('100.00');
        $this->postJson("/api/v1/invoices/{$paid}/payments", ['amount' => '100.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $input = ['amount' => '20.15', 'request_key' => (string) Str::uuid(), 'reason' => 'Correction after cash collection'];
        $move = $this->postJson("/api/v1/invoices/{$paid}/credit-note", $input)->assertCreated()->json('data.move_id');
        $this->assertDatabaseHas('invoices', ['id' => $paid, 'net_amount' => 79.85, 'paid_amount' => 79.85, 'status' => 'paid']);
        $this->assertMoveLine($move, '4000', 20.15, 0);
        $this->assertMoveLine($move, '2300', 0, 20.15);
        $this->assertDatabaseHas('student_credit_entries', ['source_type' => 'invoice_credit_note', 'source_invoice_id' => $paid, 'available_amount' => 20.15]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(2, DB::table('account_move_lines')->where('move_id', $move)->count());
    }

    public function test_credit_allocation_rejects_cross_currency_or_other_student(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login();
        $paid = $this->additionalFee('90.00');
        $this->postJson("/api/v1/invoices/{$paid}/payments", ['amount' => '90.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->postJson("/api/v1/invoices/{$paid}/credit-note", [
            'amount' => '25.10', 'request_key' => (string) Str::uuid(), 'reason' => 'Test credit',
        ])->assertCreated();
        $credit = DB::table('student_credit_entries')->first();
        $target = $this->additionalFee('30.00');
        $data = ['invoice_id' => $target, 'amount' => '10.00', 'request_key' => (string) Str::uuid(), 'reason' => 'Probe account protection'];
        $student = (array) DB::table('students')->find(1);
        unset($student['id']);
        $student['academic_code'] = 'STU-OTHER';
        $student['full_name'] = 'Synthetic second student';
        $other = DB::table('students')->insertGetId($student);
        foreach ([['currency_code' => 'USD'], ['currency_code' => 'SDG', 'student_id' => $other]] as $overrides) {
            DB::table('invoices')->where('id', $target)->update($overrides);
            $this->postJson("/api/v1/student-credits/{$credit->id}/allocate", $data)->assertUnprocessable();
        }
        $this->assertDatabaseHas('student_credit_entries', ['id' => $credit->id, 'available_amount' => 25.10]);
        $this->assertDatabaseCount('student_credit_allocations', 0);
    }

    public function test_close_is_role_scoped_requires_review_and_blocks_journals_in_locked_period_only(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('accountant');
        $date = now()->toDateString();
        $input = ['branch_id' => 1, 'locked_through' => $date, 'reason' => 'Reviewed test period', 'reconciliations_reviewed' => true];
        $this->postJson('/api/v1/fiscal-closings/lock-period', $input)->assertForbidden();
        $this->login();
        $invoice = $this->invoice();
        $draft = $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => '55.15', 'reference_no' => 'PENDING-CLOSE', 'payment_channel' => 'bankak',
        ])->assertCreated()->json('pending_payment_id');
        $this->postJson('/api/v1/fiscal-closings/lock-period', $input)->assertUnprocessable();
        $this->postJson("/api/v1/bank-review/direct-drafts/{$draft}/cancel", ['reason' => 'Test entry is not a payment'])->assertOk();
        $this->postJson('/api/v1/fiscal-closings/lock-period', array_replace($input, ['reconciliations_reviewed' => false]))->assertUnprocessable();
        $this->postJson('/api/v1/fiscal-closings/lock-period', $input)->assertCreated()->assertJsonPath('locked_through', $date);
        $this->postJson('/api/v1/fiscal-closings/lock-period', $input)->assertUnprocessable();
        $this->assertDatabaseCount('account_moves', 1);
        $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertOk()->assertJsonPath('id', $invoice);
        $secondStudent = (array) DB::table('students')->find(1);
        unset($secondStudent['id']);
        $secondStudent['academic_code'] = 'STU-LOCK-TEST';
        $otherId = DB::table('students')->insertGetId($secondStudent);
        $this->postJson('/api/v1/invoices', ['student_id' => $otherId])->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->postJson("/api/v1/invoices/{$invoice}/payments", ['amount' => '10.10', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->postJson("/api/v1/invoices/{$invoice}/credit-note", ['amount' => '1.00', 'request_key' => (string) Str::uuid(), 'reason' => 'Locked'])
            ->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('invoice_credit_notes', 0);
        $ledger = app(JournalPostingService::class);
        try {
            $ledger->postPayrollMove(1, 2, now()->subDay()->toDateString(), 'SDG', 'BACKDATE');
            $this->fail('Closed-period journal date was accepted');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('account_moves', ['ref' => 'BACKDATE']);
        }
        $this->travel(1)->days();
        $this->postJson("/api/v1/invoices/{$invoice}/payments", ['amount' => '10.10', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->getJson('/api/v1/fiscal-closings?branch_id=1')->assertJsonPath('period_locks.0.locked_through', $date);
    }
}
