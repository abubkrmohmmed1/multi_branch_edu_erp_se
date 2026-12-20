<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceLookupTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'email' => "$role@madar.edu", 'password' => 'password123',
        ])->assertOk()->json('token'));
    }

    private function web(string $role): void
    {
        $this->post('/admin/login', ['email' => "$role@madar.edu", 'password' => 'password123'])->assertRedirect('/admin');
    }

    public function test_search_finds_older_invoice_in_scope_and_role_filters_are_consistent(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('accountant');
        $fixture = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json();
        $row = (array) DB::table('invoices')->find($fixture['id']);
        unset($row['id'], $row['move_id']);
        DB::table('invoices')->where('id', $fixture['id'])->update(['invoice_number' => 'INV-LOOKUP-OLD']);
        DB::table('students')->where('id', 1)->update(['full_name' => 'طالب البحث التجريبي', 'academic_code' => 'QA-SEARCH-010']);
        for ($i = 0; $i < 53; $i++) {
            DB::table('invoices')->insert(array_replace($row, ['invoice_number' => "INV-RECENT-{$i}"]));
        }
        $other = DB::table('invoices')->insertGetId(array_replace($row, ['branch_id' => 2, 'invoice_number' => 'INV-LOOKUP-PRIVATE']));
        DB::table('invoices')->insert(array_replace($row, ['state' => 'draft', 'invoice_number' => 'INV-LOOKUP-DRAFT']));
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('meta.last_page', 2)->assertDontSee('INV-LOOKUP-OLD');
        $this->getJson('/api/v1/invoices?page=2')->assertOk()->assertSee('INV-LOOKUP-OLD');
        $this->getJson('/api/v1/invoices?q=inv-lookup-old')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fixture['id']);
        $this->getJson('/api/v1/invoices?q=QA-SEARCH')->assertOk()->assertJsonPath('meta.total', 55);
        $this->getJson('/api/v1/invoices?q='.urlencode('طالب البحث').'&status=draft')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.display_state', 'draft');
        $this->getJson('/api/v1/invoices?q=%25_')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/invoices?q=INV-LOOKUP-PRIVATE')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/invoices/{$other}")->assertNotFound();
        $first = $this->getJson('/api/v1/invoices?pagination=cursor&per_page=25&q=INV-')->assertOk()->assertJsonCount(25, 'data');
        $first->assertJsonMissingPath('data.0.print_adjustments')->assertJsonMissingPath('meta.total');
        $cursor = $first->json('meta.next_cursor');
        $this->assertNotNull($cursor);
        $second = $this->getJson('/api/v1/invoices?pagination=cursor&per_page=25&q=INV-&cursor='.$cursor)->assertOk()->assertJsonCount(25, 'data');
        $this->assertEmpty(array_intersect(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')));
        $previous = $second->json('meta.previous_cursor');
        $this->getJson('/api/v1/invoices?pagination=cursor&per_page=25&q=INV-&cursor='.$previous)->assertOk()->assertJsonPath('data.0.id', $first->json('data.0.id'));
        $this->getJson('/api/v1/invoices?pagination=cursor&per_page=100')->assertOk()->assertJsonCount(50, 'data');
        $this->getJson('/api/v1/invoices?pagination=cursor&cursor=YWJj')->assertUnprocessable();
        $this->getJson('/api/v1/invoices?q=a')->assertUnprocessable();
        $this->getJson('/api/v1/invoices?page=201')->assertUnprocessable();
        $this->getJson('/api/v1/invoices?pagination=cursor&q='.urlencode('البحث التجريبي'))->assertOk()->assertJsonCount(25, 'data');
        $this->web('accountant');
        $this->get('/admin/finance?invoice_q=INV-LOOKUP-OLD&notice_status=pending')->assertOk()->assertSee('INV-LOOKUP-OLD')->assertSee('invoice_q')->assertDontSee('INV-RECENT');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('/admin/finance/invoices?invoice_q=INV-')->assertOk()->assertSee('النتائج الأقدم')->assertDontSee('INV-LOOKUP-PRIVATE');
        $lookupSql = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        $this->assertStringNotContainsString('payment_notices', $lookupSql);
        $this->assertStringNotContainsString('select count(*) as aggregate from "invoices"', $lookupSql);
        $this->get("/admin/finance/invoices/{$other}")->assertNotFound();
    }

    public function test_detail_and_actions_respect_branch_role_and_accounting_state(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('accountant');
        $id = $this->postJson('/api/v1/invoices', ['student_id' => 1, 'draft' => true])->assertCreated()->json('id');
        $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonPath('actions.payment', false)->assertJsonPath('actions.post', true);
        $this->web('accountant');
        $url = "/admin/finance/invoices/{$id}";
        $this->get($url)->assertOk()->assertSee('تعديل بنود المسودة')->assertDontSee('تسجيل سداد');
        $this->post("{$url}/payment", [])->assertForbidden();
        $this->post("{$url}/draft", ['items' => [['label' => 'كتب تجريبية', 'amount' => '20.10'], ['label' => '', 'amount' => '']]])->assertRedirect($url);
        $this->post("{$url}/post")->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('كتب تجريبية')->assertSee('تسجيل سداد')->assertDontSee('إصدار إشعار دائن');
        $this->post("{$url}/credit", ['amount' => '2.10', 'request_key' => (string) Str::uuid(), 'reason' => 'Not allowed'])->assertForbidden();
        $cash = ['amount' => '20.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()];
        $this->post("{$url}/payment", $cash)->assertRedirect($url);
        $this->post("{$url}/payment", $cash)->assertSessionHas('status_msg')->assertRedirect($url);
        $this->post("{$url}/payment", array_replace($cash, ['amount' => '21.00']))->assertSessionHas('error_msg')->assertRedirect($url);
        $this->assertDatabaseCount('payments', 1);
        $this->get($url)->assertOk()->assertSee('RCP-');
        $bank = ['amount' => '10.00', 'payment_channel' => 'bankak', 'reference_no' => 'LOOKUP-BANK-01', 'request_key' => (string) Str::uuid()];
        $this->post("{$url}/payment", $bank)->assertRedirect($url);
        $this->assertDatabaseCount('pending_bank_payments', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->login('finance');
        $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonPath('branch_required', true)->assertJsonPath('actions.append', false);
        $this->getJson("/api/v1/invoices/{$id}?branch_id=1")->assertOk()->assertJsonPath('actions.append', true)->assertJsonPath('payment_reviews_pending', 1)->assertJsonCount(1, 'receipts');
        $this->web('finance');
        $this->post("{$url}/append", [])->assertForbidden();
        $this->get("{$url}?branch_id=1")->assertOk()->assertSee('ترحيل بند إضافي')->assertSee('إصدار إشعار دائن');
        $this->post("{$url}/append", ['label' => 'زي تجريبي', 'amount' => '15.00', 'reason' => 'Reviewed', 'request_key' => (string) Str::uuid()])->assertRedirect($url);
        $this->assertDatabaseHas('annual_invoice_items', ['invoice_id' => $id, 'label' => 'زي تجريبي', 'kind' => 'addition']);
        $this->login('guardian');
        $this->getJson("/api/v1/invoices/{$id}")->assertForbidden();
    }
    public function test_paid_cancelled_and_locked_invoice_have_different_actions(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('finance');
        $this->withHeader('X-Branch-Id', '1');
        $id = $this->postJson('/api/v1/invoices', ['student_id' => 1])->assertCreated()->json('id');
        $this->postJson("/api/v1/invoices/{$id}/payments", ['amount' => '1250000.00', 'payment_channel' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $detail = "/api/v1/invoices/{$id}?branch_id=1";
        $this->getJson($detail)->assertOk()->assertJsonPath('display_state', 'paid')->assertJsonPath('actions.payment', false)
            ->assertJsonPath('actions.credit', true)->assertJsonPath('actions.append', true);
        $this->postJson("/api/v1/invoices/{$id}/credit-note", ['amount' => '1250000.00', 'request_key' => (string) Str::uuid(), 'reason' => 'QA cancellation'])->assertCreated();
        $this->getJson($detail)->assertOk()->assertJsonPath('display_state', 'cancel')->assertJsonPath('actions.credit', false)->assertJsonPath('actions.append', false);
        $this->getJson('/api/v1/invoices?status=paid')->assertOk()->assertJsonCount(0, 'data');
        $student = (array) DB::table('students')->find(1);
        unset($student['id']);
        $student['academic_code'] = 'QA-LOCK-STUDENT';
        $another = DB::table('students')->insertGetId($student);
        $draft = $this->postJson('/api/v1/invoices', ['student_id' => $another, 'draft' => true])->assertCreated()->json('id');
        $this->postJson('/api/v1/fiscal-closings/lock-period', [
            'branch_id' => 1, 'locked_through' => now()->toDateString(), 'reason' => 'QA period', 'reconciliations_reviewed' => true,
        ])->assertCreated();
        $this->getJson("/api/v1/invoices/{$draft}?branch_id=1")->assertOk()
            ->assertJsonPath('actions.draft', true)->assertJsonPath('actions.post', false)->assertJsonPath('locked_through', now()->toDateString());
    }
}
