<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BankReviewResolutionTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $email): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123'])->assertOk()->json('token');
        $this->withToken($token)->withHeader('X-Branch-Id', '1');
    }

    private function statement(array $overrides = []): int
    {
        return DB::table('bank_statements')->insertGetId($overrides + [
            'branch_id' => 1, 'bank_name' => 'Bankak', 'reference_no' => 'REVIEW-101',
            'amount' => '29500.15', 'transaction_date' => now()->toDateString(),
        ]);
    }

    public function test_legacy_evidence_completion_does_not_post_or_modify_original_amount_and_date(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant@madar.edu');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $draft = $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => '29500.15', 'payment_channel' => 'bankak', 'reference_no' => 'REVIEW-101',
        ])->assertCreated()->json('pending_payment_id');
        $statement = $this->statement();
        $input = ['currency_code' => 'SDG', 'bank_account_ref' => 'DEMO-SDG', 'reason' => 'Synthetic statement verified'];
        $this->postJson("/api/v1/bank-review/statements/{$statement}/complete-evidence", $input)->assertForbidden();
        $this->signIn('finance@madar.edu');
        $this->getJson('/api/v1/bank-review?branch_id=1')->assertOk()->assertJsonPath('statements.data.0.id', $statement);
        $this->postJson("/api/v1/bank-review/statements/{$statement}/complete-evidence", $input)->assertOk();
        $this->assertDatabaseHas('bank_statements', [
            'id' => $statement, 'amount' => 29500.15, 'transaction_date' => now()->toDateString(),
            'currency_code' => 'SDG', 'match_status' => 'unmatched', 'confirmed_at' => null,
        ]);
        $this->assertDatabaseCount('payments', 0);
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonPath('data.0.pending_payment_id', $draft);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $statement])->assertOk();
        $this->postJson("/api/v1/bank-review/statements/{$statement}/exclude", ['reason' => 'Do not alter confirmed rows'])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('bank_reconciliation_matches', 1);
    }

    public function test_draft_can_be_corrected_in_place_and_cancelled_without_any_posting(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('finance@madar.edu');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $draft = $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => '29.15', 'payment_channel' => 'bankak', 'reference_no' => 'REVIEW-WRONG',
        ])->assertCreated()->json('pending_payment_id');
        $revise = ['invoice_id' => $invoice, 'amount' => '29500.15', 'reference_no' => 'REVIEW-101', 'reason' => 'Synthetic typo correction'];
        $this->postJson("/api/v1/bank-review/direct-drafts/{$draft}/revise", $revise)->assertOk();
        $this->assertDatabaseHas('pending_bank_payments', ['id' => $draft, 'reference_no' => 'REVIEW-101', 'amount' => 29500.15]);
        $this->assertDatabaseCount('pending_bank_payments', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bank_direct_draft_revised', 'entity_id' => $draft]);
        $this->postJson("/api/v1/bank-review/direct-drafts/{$draft}/cancel", ['reason' => 'False receipt found'])->assertOk();
        $this->postJson("/api/v1/bank-review/direct-drafts/{$draft}/revise", $revise)->assertUnprocessable();
        $this->getJson('/api/v1/bank-reconciliations')->assertJsonCount(0, 'pending_payments');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertEquals(0, DB::table('invoices')->where('id', $invoice)->value('paid_amount'));
    }

    public function test_excluded_duplicate_remains_in_history_and_legacy_match_is_not_rewritten(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('finance@madar.edu');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $draft = $this->postJson("/api/v1/invoices/{$invoice}/payments", [
            'amount' => '29500.15', 'payment_channel' => 'bank_transfer', 'reference_no' => 'REVIEW-101',
        ])->assertCreated()->json('pending_payment_id');
        $real = $this->statement(['currency_code' => 'SDG', 'bank_account_ref' => 'DEMO-SDG']);
        $duplicate = $this->statement();
        $historic = $this->statement(['match_status' => 'matched', 'reference_no' => 'OLD-01']);
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $real])->assertUnprocessable();
        $this->postJson("/api/v1/bank-review/statements/{$duplicate}/exclude", ['reason' => 'Repeat of verified row in synthetic archive'])->assertOk();
        $this->postJson("/api/v1/bank-review/statements/{$historic}/exclude", ['reason' => 'Cannot hide historic match'])->assertUnprocessable();
        $this->assertDatabaseHas('bank_statements', ['id' => $duplicate, 'exclusion_reason' => 'Repeat of verified row in synthetic archive']);
        $this->assertDatabaseHas('bank_statements', ['id' => $historic, 'match_status' => 'matched', 'excluded_at' => null]);
        $this->assertDatabaseCount('payments', 0);
        $this->postJson("/api/v1/bank-review/statements/{$duplicate}/restore", ['reason' => 'Verify restored row enters review'])->assertOk();
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $real])->assertUnprocessable();
        $this->postJson("/api/v1/bank-review/statements/{$duplicate}/exclude", ['reason' => 'Duplicate verified again'])->assertOk();
        $this->postJson("/api/v1/bank-payments/{$draft}/confirm", ['statement_id' => $real])->assertOk();
        $this->assertDatabaseCount('payments', 1);
    }
}
