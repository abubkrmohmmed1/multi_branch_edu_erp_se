<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    public function test_installments_and_duplicate_reference_protection(): void
    {
        $this->seed(InitialErpSeeder::class);
        $accToken = $this->loginAs('accountant@madar.edu');

        $invId = $this->withToken($accToken)->postJson('/api/v1/invoices', [
            'student_id' => 1,
            'include_transport' => true,
        ])->assertStatus(201)->assertJsonPath('net_amount', 1430000)->json('id');

        $this->withToken($accToken)->postJson("/api/v1/invoices/{$invId}/payments", [
            'amount' => 700000,
            'payment_channel' => 'bankak',
            'reference_no' => 'BNK-994021',
        ])->assertStatus(201)->assertJsonPath('status', 'pending_match');

        // Duplicate reference_no rejected
        $this->withToken($accToken)->postJson("/api/v1/invoices/{$invId}/payments", [
            'amount' => 200000,
            'payment_channel' => 'bankak',
            'reference_no' => 'BNK-994021',
        ])->assertStatus(422);
    }

    public function test_guardian_and_staff_payment_notices_reconciled_by_accountant(): void
    {
        $this->seed(InitialErpSeeder::class);
        $accToken = $this->loginAs('accountant@madar.edu');
        $admToken = $this->loginAs('admissions@madar.edu');
        $guardianToken = $this->loginAs('guardian@madar.edu');

        $invId = $this->withToken($accToken)->postJson('/api/v1/invoices', ['student_id' => 1])->json('id');

        // Guardian submits notice for partial amount
        $n1 = $this->withToken($guardianToken)->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invId,
            'amount' => 500000,
            'reference_no' => 'BNK-GUARD-01',
        ])->assertStatus(201)->json('id');

        // Admissions staff submits notice for remaining amount
        $n2 = $this->withToken($admToken)->postJson('/api/v1/payment-notices', [
            'invoice_id' => $invId,
            'amount' => 750000,
            'reference_no' => 'BNK-STAFF-02',
        ])->assertStatus(201)->json('id');

        $this->withToken($accToken)->getJson('/api/v1/payment-notices')->assertJsonCount(2, 'data');

        $this->withToken($accToken)->postJson("/api/v1/payment-notices/{$n1}/approve", ['statement_id' => 999])
            ->assertUnprocessable()->assertJsonPath('match_status', 'review');
        $this->assertDatabaseCount('payments', 0);

        $this->withToken($accToken)->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'بنكك', 'bank_account_ref' => 'MAIN-SDG', 'currency_code' => 'SDG',
            'entries' => [
                ['reference_no' => 'BNK-GUARD-01', 'amount' => 500000, 'transaction_date' => now()->toDateString()],
                ['reference_no' => 'BNK-STAFF-02', 'amount' => 750000, 'transaction_date' => now()->toDateString()],
            ],
        ])->assertCreated()->assertJsonPath('summary.ready', 2)->assertJsonPath('summary.matched', 0);
        foreach ([[$n1, 'BNK-GUARD-01', 'partial'], [$n2, 'BNK-STAFF-02', 'paid']] as [$id, $ref, $status]) {
            $statement = DB::table('bank_statements')->where('reference_no', $ref)->value('id');
            $receipt = $this->withToken($accToken)->postJson("/api/v1/payment-notices/{$id}/approve", ['statement_id' => $statement])
                ->assertOk()->assertJsonPath('invoice_status', $status)->json('receipt_number');
            $this->assertDatabaseHas('account_moves', ['ref' => $receipt]);
        }
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('bank_reconciliation_matches', 2);
    }

    public function test_numeric_only_reference_can_match_a_guardian_notice(): void
    {
        $this->seed(InitialErpSeeder::class);
        $accountant = $this->loginAs('accountant@madar.edu');
        $guardian = $this->loginAs('guardian@madar.edu');
        $invoice = $this->withToken($accountant)->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        // PHP turns this key into an integer when building the grouped reference lookup.
        $ref = '302607190108';
        $notice = $this->withToken($guardian)->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'reference_no' => $ref, 'amount' => '100000.15',
        ])->assertCreated()->json('id');
        $this->withToken($accountant)->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => 'TEST-SDG', 'currency_code' => 'SDG',
            'entries' => [['reference_no' => $ref, 'amount' => '100000.15', 'transaction_date' => now()->toDateString()]],
        ])->assertCreated()->assertJsonPath('summary.ready', 1);
        $statement = DB::table('bank_statements')->where('reference_no', $ref)->value('id');
        $this->assertDatabaseCount('payments', 0);
        $this->getJson('/api/v1/payment-notices')->assertOk()->assertJsonPath('data.0.id', $notice)
            ->assertJsonPath('data.0.statement_candidate.id', $statement);
        $this->postJson("/api/v1/payment-notices/{$notice}/approve", ['statement_id' => $statement])
            ->assertOk()->assertJsonPath('match_status', 'matched');
        $this->assertDatabaseHas('payments', ['invoice_id' => $invoice, 'reference_no' => $ref, 'amount' => 100000.15]);
        $this->assertDatabaseCount('bank_reconciliation_matches', 1);
    }

    public function test_arabic_indic_reference_matches_legacy_rows_and_does_not_duplicate_them(): void
    {
        $this->seed(InitialErpSeeder::class);
        $accountant = $this->loginAs('accountant@madar.edu');
        $guardian = $this->loginAs('guardian@madar.edu');
        $invoice = $this->withToken($accountant)->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $notice = $this->withToken($guardian)->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'reference_no' => '٠٢٢٣٤٥٦٧٨٩١', 'amount' => '100000.15',
        ])->assertCreated()->assertJsonPath('reference_no', '02234567891')->json('id');
        $this->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'reference_no' => '02234567891', 'amount' => '100000.15',
        ])->assertUnprocessable();
        DB::table('payment_notices')->where('id', $notice)->update(['reference_no' => '٠٢٢٣٤٥٦٧٨٩١']);
        $statement = DB::table('bank_statements')->insertGetId([
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => '٠٠١ ٢٣٤٥', 'currency_code' => 'SDG',
            'reference_no' => '۰۲۲۳۴۵۶۷۸۹۱', 'amount' => '100000.15', 'transaction_date' => now()->toDateString(),
        ]);
        $this->withToken($accountant)->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'bank_account_ref' => '0012345', 'currency_code' => 'SDG',
            'entries' => [['reference_no' => '02234567891', 'amount' => '100000.15', 'transaction_date' => now()->toDateString()]],
        ])->assertCreated()->assertJsonPath('summary.repeated', 1);
        $this->getJson('/api/v1/payment-notices')->assertOk()->assertJsonPath('data.0.statement_candidate.id', $statement);
        $this->postJson("/api/v1/payment-notices/{$notice}/approve", ['statement_id' => $statement])->assertOk();
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'reference_no' => '۰۲۲۳۴۵۶۷۸۹۱']);
        $this->assertDatabaseHas('payments', ['invoice_id' => $invoice, 'reference_no' => '02234567891']);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_bank_statement_import_and_fiscal_year_closing(): void
    {
        $this->seed(InitialErpSeeder::class);
        $finToken = $this->loginAs('finance@madar.edu');

        $invId = $this->withToken($finToken)->postJson('/api/v1/invoices', ['student_id' => 1])->json('id');
        $this->withToken($finToken)->postJson("/api/v1/invoices/{$invId}/payments", [
            'amount' => 500000,
            'payment_channel' => 'bankak',
            'reference_no' => 'BNK-771001',
        ])->assertStatus(201);

        $this->withToken($finToken)->postJson('/api/v1/bank-reconciliations/import', [
            'branch_id' => 1,
            'bank_name' => 'بنك الخرطوم - بنكك', 'bank_account_ref' => 'MAIN-SDG', 'currency_code' => 'SDG',
            'entries' => [
                ['reference_no' => 'BNK-771001', 'amount' => 500000, 'transaction_date' => now()->toDateString()],
                ['reference_no' => 'BNK-999888', 'amount' => 300000, 'transaction_date' => now()->toDateString()],
            ],
        ])->assertStatus(201)->assertJsonPath('summary.ready', 1)->assertJsonPath('summary.unmatched', 1);

        $draft = DB::table('pending_bank_payments')->where('reference_no', 'BNK-771001')->value('id');
        $statement = DB::table('bank_statements')->where('reference_no', 'BNK-771001')->value('id');
        $this->withToken($finToken)->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement, 'branch_id' => 1])
            ->assertOk()->assertJsonPath('match_status', 'matched');

        // The legacy rollover mistook unpaid receivables for income; it cannot run now.
        $this->withToken($finToken)->postJson('/api/v1/fiscal-closings/close-year', [
            'branch_id' => 1, 'closed_year' => '2026-2027', 'next_year' => '2027-2028',
        ])->assertUnprocessable();
        $this->assertEquals(0, (float) DB::table('students')->where('id', 1)->value('opening_balance'));
        $this->assertDatabaseCount('fiscal_closings', 0);
    }

    public function test_financial_settings_drive_payroll_and_stakeholder_reports_respect_roles(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 0));
        $this->seed(InitialErpSeeder::class);
        $finToken = $this->loginAs('finance@madar.edu');
        $accToken = $this->loginAs('accountant@madar.edu');
        $hrToken = $this->loginAs('hr@madar.edu');
        $supToken = $this->loginAs('supervisor@madar.edu');
        $adminToken = $this->loginAs('admin@madar.edu');

        // Configure complete financial settings for branch 1
        $this->withToken($finToken)->putJson('/api/v1/financial-settings', [
            'branch_id' => 1,
            'default_currency' => 'SDG',
            'active_academic_year' => '2026-2027',
            'default_invoice_due_days' => 20,
            'default_sibling_discount_percent' => 15,
            'tax_vat_percent' => 10,
            'invoice_tax_enabled' => true,
            'late_fee_penalty_percent' => 2,
            'payroll_housing_allowance_percent' => 10,
            'payroll_transport_allowance_fixed' => 20000,
            'payroll_social_insurance_percent' => 5,
            'payroll_income_tax_percent' => 10,
            'payroll_absence_day_deduction_percent' => 100,
            'payroll_working_days_per_month' => 30,
            'auto_deduct_absences_in_payroll' => true,
            'accepted_payment_channels' => ['cash', 'bankak'],
        ])->assertStatus(200);

        // Invoice applies 10% VAT tax configured in financial settings (1250000 + 10% = 1375000)
        $this->withToken($accToken)->postJson('/api/v1/invoices', ['student_id' => 1])
            ->assertStatus(201)
            ->assertJsonPath('net_amount', 1375000);

        // Add employee with basic 300000 and 3 absent days in 2026-10
        $empId = $this->withToken($hrToken)->postJson('/api/v1/employees', [
            'branch_id' => 1,
            'full_name' => 'أ. عادل محمد',
            'email' => 'adel.moh@madar.edu',
            'job_title' => 'معلم',
            'contract_type' => 'full_time',
            'basic_salary' => 300000,
            'currency_code' => 'SDG',
            'hire_date' => '2026-09-01',
        ])->assertStatus(201)->json('id');

        foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $d) {
            DB::table('employee_attendances')->insert([
                'branch_id' => 1,
                'employee_id' => $empId,
                'attendance_date' => $d,
                'status' => 'absent',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Policy math: basic 300000 + housing(30000) + transport(20000) = gross 350000
        // Deductions: social(15000) + tax 10% of 350000(35000) + 3 absent days (3 * 10000 = 30000) = 80000
        // Net = 350000 - 80000 = 270000
        $runId = $this->withToken($hrToken)->postJson('/api/v1/payrolls/generate', [
            'branch_id' => 1,
            'payroll_month' => '2026-10',
        ])->assertStatus(201)
            ->assertJsonPath('total_gross', 350000)
            ->assertJsonPath('total_deductions', 80000)
            ->assertJsonPath('total_net', 270000)
            ->json('id');

        $this->withToken($hrToken)->getJson("/api/v1/payrolls/{$runId}")
            ->assertStatus(200)
            ->assertJsonPath('items.0.absence_days', 3)
            ->assertJsonPath('items.0.absence_deduction', 30000);

        // Stakeholder Reports: Accountant sees financial only; HR sees hr_payroll only; Supervisor sees academic only
        $accReport = $this->withToken($accToken)->getJson('/api/v1/reports/overview')->assertStatus(200);
        $this->assertContains('financial', $accReport->json('available_sections'));
        $this->assertNotContains('hr_payroll', $accReport->json('available_sections'));
        $this->assertNotContains('academic', $accReport->json('available_sections'));

        $hrReport = $this->withToken($hrToken)->getJson('/api/v1/reports/overview')->assertStatus(200);
        $this->assertContains('hr_payroll', $hrReport->json('available_sections'));
        $this->assertNotContains('financial', $hrReport->json('available_sections'));

        $supReport = $this->withToken($supToken)->getJson('/api/v1/reports/overview')->assertStatus(200);
        $this->assertContains('academic', $supReport->json('available_sections'));
        $this->assertNotContains('financial', $supReport->json('available_sections'));

        // Super Admin sees all sections + printable export works
        $adminReport = $this->withToken($adminToken)->getJson('/api/v1/reports/overview')->assertStatus(200);
        $this->assertContains('financial', $adminReport->json('available_sections'));
        $this->assertContains('academic', $adminReport->json('available_sections'));
        $this->assertContains('hr_payroll', $adminReport->json('available_sections'));

        $this->withToken($accToken)->get('/api/v1/reports/export')
            ->assertStatus(200)
            ->assertSee('التقرير المالي والمطابقة والتحصيل')
            ->assertDontSee('تقرير الموارد البشرية والرواتب');
    }
}
