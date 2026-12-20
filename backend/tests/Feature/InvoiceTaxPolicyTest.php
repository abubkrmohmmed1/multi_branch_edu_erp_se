<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InvoiceTaxPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/finance/invoice-tax';

    private function as(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => "$role@madar.edu", 'password' => 'password123'])->assertOk()->json('token'));
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', "$role@madar.edu")->value('id'), 'admin_branch_id' => 1]);
    }

    public function test_tax_is_off_by_default_explicit_per_branch_and_never_edits_old_invoice(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->as('accountant');
        $this->get(self::URL)->assertForbidden();
        $input = ['branch_id' => 1, 'invoice_tax_enabled' => '1', 'tax_vat_percent' => '5.00'];
        $this->post(self::URL, $input)->assertForbidden();
        $id = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->assertJsonPath('net_amount', 1250000)->json('id');
        $invoice = DB::table('invoices')->find($id);
        $move = DB::table('account_moves')->find($invoice->move_id);
        $this->assertDatabaseMissing('account_accounts', ['branch_id' => 1, 'code' => '2400']);
        $this->as('finance');
        $this->get(self::URL)->assertOk()->assertSee('غير مفعّلة');
        $this->post(self::URL, array_replace($input, ['tax_vat_percent' => '0']))->assertSessionHasErrors('tax_vat_percent');
        $this->post(self::URL, $input)->assertRedirect(self::URL.'?branch_id=1');
        $next = $this->get(self::URL.'?branch_id=1')->assertOk()->assertSee('مفعّلة');
        $next->assertSee('5');
        $this->assertDatabaseHas('branches', ['id' => 1, 'invoice_tax_enabled' => true, 'invoice_tax_percent' => 5]);
        $this->assertDatabaseHas('branches', ['id' => 2, 'invoice_tax_enabled' => null]);
        $this->assertEquals($invoice, DB::table('invoices')->find($id));
        $this->assertEquals($move, DB::table('account_moves')->find($invoice->move_id));
        $this->assertDatabaseCount('account_moves', 1);
    }

    public function test_old_rate_without_choice_requires_review_and_unrelated_account_collision_blocks_posting(): void
    {
        $this->seed(InitialErpSeeder::class);
        DB::table('financial_settings')->insert(['branch_id' => 1, 'tax_vat_percent' => 5]);
        $this->as('finance');
        $this->get(self::URL)->assertOk()->assertSee('توجد نسبة قديمة دون قرار تفعيل');
        $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertUnprocessable()->assertJsonValidationErrors('invoice_tax_enabled');
        $this->assertDatabaseCount('invoices', 0);
        $this->post(self::URL, ['branch_id' => 1, 'invoice_tax_enabled' => '1', 'tax_vat_percent' => '5.00'])->assertRedirect();
        DB::table('account_accounts')->insert(['branch_id' => 1, 'code' => '2400', 'name' => 'Unrelated liability', 'account_type' => 'liability_payable', 'reconcile' => true]);
        $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('account_moves', 0);
        $this->assertDatabaseHas('account_accounts', ['branch_id' => 1, 'code' => '2400', 'name' => 'Unrelated liability']);
    }
}
