<?php

namespace Tests\Feature;

use App\Services\Accounting\BankakReceiptReader;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BankakReceiptReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_is_branch_scoped_and_never_changes_payment_amount_reference_or_financial_records(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->signIn('guardian');
        Storage::fake('local');
        $notice = $this->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'reference_no' => '10203040506', 'amount' => '20000.50',
            'receipt_image_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+ZkAAAAASUVORK5CYII=',
        ])->assertCreated()->json('id');
        $url = "/api/v1/payment-notices/{$notice}/analyze-receipt";
        $this->postJson($url, ['branch_id' => 1])->assertForbidden();
        $this->signIn('accountant');
        $this->postJson($url, ['branch_id' => 2])->assertForbidden();
        $this->mock(BankakReceiptReader::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([
                'supported' => true, 'format' => 'green_ar', 'uncertain_fields' => [],
                'transaction_number_missing' => true, 'transaction_number_unverified' => true,
                'fields' => ['reference_no' => null, 'amount' => '20001.50', 'recipient' => 'Synthetic Recipient', 'date_time' => '2026-12-12 01:02:03'],
            ]);
        });
        $this->postJson($url, ['branch_id' => 1])->assertOk()->assertJsonPath('transaction_number_missing', true)
            ->assertJsonPath('fields.reference_no', null)->assertJsonPath('reference_mismatch', null)
            ->assertJsonPath('amount_mismatch', true)->assertJsonPath('declared.reference_no', '10203040506');
        $this->assertDatabaseHas('payment_notices', ['id' => $notice, 'receipt_reference_missing' => true,
            'reference_no' => '10203040506', 'amount' => 20000.50, 'status' => 'pending']);
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonPath('payment_notices.0.receipt_reference_missing', true)
            ->assertDontSee('Synthetic Recipient');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_reconciliation_matches', 0);
        $this->assertDatabaseCount('account_moves', 1);
    }

    public function test_unconfigured_bank_falls_back_to_manual_review_without_using_bankak_parser(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $invoice = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->signIn('guardian');
        Storage::fake('local');
        $notice = $this->postJson('/api/v1/portal/payment-notices', [
            'invoice_id' => $invoice, 'reference_no' => 'BRANCH-TRANSFER-10', 'amount' => '500.00', 'bank_name' => 'Synthetic Other Bank',
            'receipt_image_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+ZkAAAAASUVORK5CYII=',
        ])->assertCreated()->json('id');
        $this->signIn('accountant');
        $this->mock(BankakReceiptReader::class)->shouldNotReceive('read');
        $this->postJson("/api/v1/payment-notices/{$notice}/analyze-receipt", ['branch_id' => 1])->assertOk()
            ->assertJsonPath('supported', false)->assertJsonPath('transaction_number_missing', false);
        $this->assertDatabaseHas('payment_notices', ['id' => $notice, 'status' => 'pending', 'receipt_reference_missing' => false]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unrecognized_image_has_no_inferred_transaction_number(): void
    {
        $reader = new BankakReceiptReader;
        $result = $reader->read('not an image');
        $this->assertFalse($result['supported']);
        $this->assertTrue($result['transaction_number_unverified']);
        $this->assertSame([], $result['fields']);
    }

    private function signIn(string $actor): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => "{$actor}@madar.edu", 'password' => 'password123'])
            ->assertOk()->json('token'));
    }
}
