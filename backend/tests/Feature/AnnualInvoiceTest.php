<?php

namespace Tests\Feature;

use App\Services\Accounting\JournalPostingService;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnnualInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'email' => "$role@madar.edu", 'password' => 'password123',
        ])->assertOk()->json('token'));
    }

    private function issue(array $input = [])
    {
        return $this->postJson('/api/v1/invoices', ['student_id' => 1] + $input);
    }

    private function addition(): array
    {
        return ['label' => 'الزي المدرسي', 'amount' => '20.15', 'reason' => 'Internal approval', 'request_key' => (string) Str::uuid()];
    }

    public function test_draft_is_unique_editable_private_and_posts_once(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $input = ['draft' => true, 'request_key' => (string) Str::uuid(), 'items' => [['label' => 'كتب', 'amount' => '20.15']]];
        $invoice = $this->issue($input)->assertCreated()->assertJsonPath('state', 'draft')->assertJsonPath('move_id', null)->json('id');
        $this->issue($input)->assertOk()->assertJsonPath('id', $invoice)->assertJsonPath('created', false);
        $this->issue(array_replace($input, ['include_transport' => true]))->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->issue(['request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('id', $invoice);
        $this->issue(array_replace($input, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->putJson("/api/v1/invoices/{$invoice}/draft-items", ['items' => [['label' => 'كتب عربية', 'amount' => '15.27']]])
            ->assertOk()->assertJsonPath('print_adjustments.0.amount', '15.27');
        $this->assertDatabaseCount('account_moves', 0);
        $this->assertDatabaseCount('invoices', 1);
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonCount(0, 'invoices');
        $this->signIn('accountant');
        $this->postJson("/api/v1/invoices/{$invoice}/payments", ['amount' => '10.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson("/api/v1/invoices/{$invoice}/post-draft")->assertOk()->assertJsonPath('state', 'posted')->assertJsonPath('print_adjustments.0.kind', 'initial');
        $this->postJson("/api/v1/invoices/{$invoice}/post-draft")->assertOk();
        $this->putJson("/api/v1/invoices/{$invoice}/draft-items", ['items' => []])->assertConflict();
        $this->assertDatabaseCount('account_moves', 1);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'net_amount' => 1250015.27]);
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonCount(1, 'invoices')->assertJsonPath('invoices.0.print_adjustments.0.label', 'كتب عربية');
    }

    public function test_posted_addition_keeps_original_move_and_receipt_and_credit_reconciles(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('accountant');
        $invoice = $this->issue()->assertCreated()->json();
        $id = $invoice['id'];
        $original = DB::table('account_moves')->find($invoice['move_id']);
        $this->postJson("/api/v1/invoices/{$id}/payments", ['amount' => '1250000.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $receipt = DB::table('payments')->first();
        $item = $this->addition();
        $this->postJson("/api/v1/invoices/{$id}/annual-items", $item)->assertForbidden();
        $this->signIn('finance');
        $this->withHeader('X-Branch-Id', '2')->postJson("/api/v1/invoices/{$id}/annual-items", $item)->assertForbidden();
        $this->withHeader('X-Branch-Id', '1')->postJson("/api/v1/invoices/{$id}/annual-items", $item)
            ->assertCreated()->assertJsonPath('status', 'partial')->assertJsonPath('invoice_number', $invoice['invoice_number'])
            ->assertJsonPath('print_payment_split.base', '1250000.00')->assertJsonPath('print_payment_split.named_items', '0.00');
        $this->postJson("/api/v1/invoices/{$id}/annual-items", $item)->assertOk();
        $this->postJson("/api/v1/invoices/{$id}/annual-items", array_replace($item, ['amount' => '20.16']))->assertUnprocessable();
        $this->assertEquals($original, DB::table('account_moves')->find($invoice['move_id']));
        $this->assertEquals($receipt, DB::table('payments')->first());
        $this->assertDatabaseHas('invoices', ['id' => $id, 'paid_amount' => 1250000, 'net_amount' => 1250020.15]);
        $this->assertDatabaseCount('annual_invoice_items', 1);
        $jr = DB::table('annual_invoice_items')->first();
        $this->assertNotEquals($invoice['move_id'], $jr->move_id);
        $note = ['amount' => '5.05', 'reason' => 'Internal credit review', 'request_key' => (string) Str::uuid()];
        DB::table('annual_invoice_items')->where('id', $jr->id)->update(['amount' => '20.14']);
        $this->postJson("/api/v1/invoices/{$id}/credit-note", $note)->assertUnprocessable();
        DB::table('annual_invoice_items')->where('id', $jr->id)->update(['amount' => '20.15']);
        $this->postJson("/api/v1/invoices/{$id}/credit-note", $note)->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'paid_amount' => 1250000, 'net_amount' => 1250015.10]);
        $this->postJson('/api/v1/fiscal-closings/lock-period', [
            'branch_id' => 1, 'locked_through' => now()->toDateString(), 'reason' => 'Annual period test', 'reconciliations_reviewed' => true,
        ])->assertCreated();
        $this->postJson("/api/v1/invoices/{$id}/annual-items", $this->addition())->assertUnprocessable()->assertJsonValidationErrors('posting_date');
        $this->signIn('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.print_base_gross', '1250000.00')->assertJsonPath('invoices.0.print_adjustments.0.amount', '20.15')
            ->assertJsonPath('invoices.0.print_adjustments.1.amount', '-5.05')->assertJsonPath('invoices.0.print_payment_split', null)->assertDontSee('Internal approval')->assertDontSee('Internal credit review');
    }

    public function test_duplicate_review_preserves_originals_and_requires_formal_correction(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->signIn('finance');
        $invoice = $this->issue()->assertCreated()->json('id');
        DB::table('annual_invoice_slots')->delete(); // Emulate records created before the annual controls.
        $legacy = (array) DB::table('invoices')->find($invoice);
        unset($legacy['id']);
        $legacy['invoice_number'] = 'INV-QA-LEGACY-DUP';
        $legacy['move_id'] = app(JournalPostingService::class)->postInvoiceMove(1, $legacy['net_amount'], now()->toDateString(), 'SDG', $legacy['invoice_number'], 1);
        $duplicate = DB::table('invoices')->insertGetId($legacy);
        $this->getJson('/api/v1/invoices/annual-duplicates?branch_id=1')->assertOk()->assertJsonPath('data.0.invoices.1.id', $duplicate);
        $this->getJson('/api/v1/invoices/annual-duplicates?branch_id=2')->assertOk()->assertJsonCount(0, 'data');
        $this->issue()->assertConflict();
        $this->postJson("/api/v1/invoices/{$invoice}/annual-items", $this->addition())->assertConflict();
        $this->postJson("/api/v1/invoices/{$invoice}/resolve-annual-duplicate", ['reason' => 'Reviewed'])->assertUnprocessable();
        $this->postJson("/api/v1/invoices/{$duplicate}/credit-note", ['amount' => '1250000.00', 'reason' => 'Duplicate', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->postJson("/api/v1/invoices/{$invoice}/resolve-annual-duplicate", ['reason' => 'Reviewed'])->assertOk()->assertJsonPath('id', $invoice);
        $this->issue()->assertOk()->assertJsonPath('id', $invoice);
        $this->postJson("/api/v1/invoices/{$invoice}/annual-items", $this->addition())->assertCreated();
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('invoices', ['id' => $duplicate, 'state' => 'cancel', 'move_id' => $legacy['move_id']]);
    }
}
