<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Odoo17AccountingTest extends TestCase
{
    use RefreshDatabase;

    private function seedContext(): array
    {
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'فرع الخرطوم',
            'code' => 'KRT',
            'city' => 'الخرطوم',
            'country' => 'Sudan',
            'currency_code' => 'SDG',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $userId = DB::table('users')->insertGetId([
            'branch_id' => $branchId,
            'name' => 'محاسب الاختبار',
            'email' => 'accountant@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $studentId = DB::table('students')->insertGetId([
            'branch_id' => $branchId,
            'academic_code' => 'STD-1001',
            'full_name' => 'أحمد محمد',
            'grade_level' => 'Grade 1',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $feeId = DB::table('fee_structures')->insertGetId([
            'branch_id' => $branchId,
            'grade_level' => 'Grade 1',
            'academic_year' => '2026-2027',
            'tuition_amount' => 1000.00,
            'transport_fee' => 200.00,
            'currency_code' => 'SDG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'accountant@test.local',
            'password' => 'secret123',
        ])->assertOk();
        $token = $loginRes->json('token');

        return [
            'branch_id' => $branchId,
            'user_id' => $userId,
            'student_id' => $studentId,
            'fee_id' => $feeId,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'X-Branch-Id' => (string) $branchId,
            ],
        ];
    }

    private function assertLedgerBalanced(int $branchId): void
    {
        $totals = DB::table('account_move_lines')
            ->where('branch_id', $branchId)
            ->selectRaw('ROUND(SUM(debit), 2) as total_debit, ROUND(SUM(credit), 2) as total_credit')
            ->first();

        $this->assertNotNull($totals);
        $this->assertGreaterThan(0, (float) $totals->total_debit);
        $this->assertEquals((float) $totals->total_debit, (float) $totals->total_credit);
    }

    public function test_invoice_payment_credit_note_bankak_payroll_and_trial_balance_are_balanced(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 0));
        $ctx = $this->seedContext();

        // 1. Invoice creation
        $invRes = $this->withHeaders($ctx['headers'])->postJson('/api/v1/invoices', [
            'student_id' => $ctx['student_id'],
            'fee_structure_id' => $ctx['fee_id'],
            'academic_year' => '2026-2027',
        ]);
        $invRes->assertStatus(201)->assertJsonPath('status', 'unpaid');
        $invoiceId = $invRes->json('id');

        $invoice = DB::table('invoices')->where('id', $invoiceId)->first();
        $this->assertNotNull($invoice->move_id);
        $this->assertEquals('posted', $invoice->state);
        $this->assertLedgerBalanced($ctx['branch_id']);

        // 2. Partial cash payment
        $payRes = $this->withHeaders($ctx['headers'])->postJson("/api/v1/invoices/{$invoiceId}/payments", [
            'amount' => 400,
            'payment_channel' => 'cash',
            'reference_no' => 'ODOO-CASH-CONTROL',
        ]);
        $payRes->assertStatus(201)->assertJsonPath('status', 'partial');
        $this->assertLedgerBalanced($ctx['branch_id']);

        // 3. Bankak notice approval + bank statement reconciliation
        $guardianId = DB::table('guardians')->insertGetId([
            'national_id' => '9911223344',
            'full_name' => 'ولي الأمر',
            'phone' => '0912345678',
            'relationship_type' => 'father',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statementId = DB::table('bank_statements')->insertGetId([
            'branch_id' => $ctx['branch_id'],
            'bank_name' => 'بنكك',
            'bank_account_ref' => 'MAIN-SDG',
            'currency_code' => 'SDG',
            'reference_no' => 'BNK-REF-991',
            'amount' => 600,
            'transaction_date' => now()->toDateString(),
            'match_status' => 'unmatched',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $noticeId = DB::table('payment_notices')->insertGetId([
            'branch_id' => $ctx['branch_id'],
            'invoice_id' => $invoiceId,
            'guardian_id' => $guardianId,
            'bank_name' => 'بنكك',
            'reference_no' => 'BNK-REF-991',
            'amount' => 600,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $approveRes = $this->withHeaders($ctx['headers'])->postJson("/api/v1/payment-notices/{$noticeId}/approve", ['statement_id' => $statementId]);
        $approveRes->assertStatus(200)->assertJsonPath('invoice_status', 'paid');
        $this->assertDatabaseHas('bank_statements', [
            'branch_id' => $ctx['branch_id'],
            'reference_no' => 'BNK-REF-991',
            'match_status' => 'matched',
            'reconciled' => 1,
        ]);
        $this->assertDatabaseHas('bank_reconciliation_matches', [
            'branch_id' => $ctx['branch_id'],
            'payment_notice_id' => $noticeId,
        ]);
        $this->assertLedgerBalanced($ctx['branch_id']);

        // 4. Credit note reversal on a fresh unpaid invoice
        $secondStudent = (array) DB::table('students')->find($ctx['student_id']);
        unset($secondStudent['id']);
        $secondStudent['academic_code'] = 'STU-SECOND-CREDIT-TEST';
        $secondId = DB::table('students')->insertGetId($secondStudent);
        $inv2Res = $this->withHeaders($ctx['headers'])->postJson('/api/v1/invoices', [
            'student_id' => $secondId,
            'fee_structure_id' => $ctx['fee_id'],
            'academic_year' => '2026-2027',
        ]);
        $inv2Res->assertStatus(201);
        $inv2Id = $inv2Res->json('id');

        $cnRes = $this->withHeaders($ctx['headers'])->postJson("/api/v1/invoices/{$inv2Id}/credit-note", [
            'amount' => '1000.00',
            'request_key' => 'feea2621-726c-4e05-84ae-ea04d7590c5a',
            'reason' => 'إلغاء فاتورة',
        ]);
        $cnRes->assertStatus(201);
        $this->assertDatabaseHas('invoices', [
            'id' => $inv2Id,
            'state' => 'cancel',
        ]);
        $this->assertLedgerBalanced($ctx['branch_id']);

        // 5. Payroll run
        DB::table('employees')->insert([
            'branch_id' => $ctx['branch_id'],
            'employee_code' => 'EMP-01',
            'full_name' => 'أستاذ علي',
            'job_title' => 'معلم',
            'basic_salary' => 5000,
            'hire_date' => '2026-09-01',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payrollRes = $this->withHeaders($ctx['headers'])->postJson('/api/v1/payrolls/generate', [
            'branch_id' => $ctx['branch_id'],
            'payroll_month' => '2026-11',
        ]);
        $payrollRes->assertStatus(201);
        $this->assertLedgerBalanced($ctx['branch_id']);

        // 6. ReportController trial balance
        $reportRes = $this->withHeaders($ctx['headers'])->getJson('/api/v1/reports/overview?branch_id=' . $ctx['branch_id']);
        $reportRes->assertStatus(200);
        $trialBalance = $reportRes->json('sections.financial.trial_balance');
        $this->assertIsArray($trialBalance);
        $this->assertNotEmpty($trialBalance);

        $tbDebit = round(collect($trialBalance)->sum('debit'), 2);
        $tbCredit = round(collect($trialBalance)->sum('credit'), 2);
        $this->assertEquals($tbDebit, $tbCredit);
    }
}
