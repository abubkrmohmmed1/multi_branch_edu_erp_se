<?php

namespace Tests\Feature;

use App\Services\InvoicePrintMetadata;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InvoicePrintMetadataTest extends TestCase
{
    use RefreshDatabase;

    private const CONTACT = '/admin/institution/invoice-print-contact';

    private function user(string $role): object
    {
        return DB::table('users')->where('email', $role.'@madar.edu')->first();
    }

    private function token(string $role): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $role.'@madar.edu',
            'password' => 'password123',
        ])->assertOk()->json('token');
    }

    private function invoiceRow(string $number, int $branchId, int $studentId): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_number' => $number, 'branch_id' => $branchId, 'student_id' => $studentId,
            'academic_year' => '2026-2027', 'currency_code' => 'SDG',
            'gross_amount' => '20.25', 'net_amount' => '20.25', 'paid_amount' => '0.10',
            'status' => 'partial', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_contact_settings_stay_on_the_browser_origin_behind_tls_termination(): void
    {
        $this->seed(InitialErpSeeder::class);
        config(['app.url' => 'https://erp.example.test']);
        $this->withSession(['admin_user_id' => $this->user('admin')->id]);
        $origin = 'http://erp.example.test';
        $proxyHeaders = ['X-Forwarded-Proto' => 'https'];

        $page = $this->get($origin.self::CONTACT.'?print_branch_id=1', $proxyHeaders)->assertOk();
        preg_match_all('/<form method="(GET|POST)" action="([^"]*invoice-print-contact)"/', $page->getContent(), $forms, PREG_SET_ORDER);
        $this->assertSame(['GET', 'POST'], array_column($forms, 1));
        $this->assertSame([self::CONTACT, self::CONTACT], array_column($forms, 2));
        $this->get($origin.'/admin/institution', $proxyHeaders)->assertOk()
            ->assertSee('href="'.self::CONTACT.'"', false);
        $page->assertSee('href="/admin/institution"', false)->assertSee('name="_token"', false);

        $this->post($origin.self::CONTACT, [
            'print_branch_id' => 1, 'address' => 'Same origin QA address',
        ], $proxyHeaders)->assertStatus(302)
            ->assertHeader('Location', self::CONTACT.'?print_branch_id=1')
            ->assertSessionHas('status_msg');
        $this->assertDatabaseHas('invoice_print_contacts', ['scope' => 'branch:1', 'branch_id' => 1]);
    }

    public function test_social_links_are_optional_and_bare_domains_are_saved_as_https(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->withSession(['admin_user_id' => $this->user('admin')->id]);
        $form = ['print_branch_id' => '', 'address' => 'School QA address', 'phones' => '+249 000 001'];
        $this->post(self::CONTACT, $form)->assertRedirect(self::CONTACT)->assertSessionHasNoErrors();
        $this->assertSame([], json_decode(DB::table('invoice_print_contacts')->where('scope', 'school')->value('profile'), true)['social_links']);

        $this->post(self::CONTACT, [...$form, 'social_links' => implode("\r\n", [
            'tiktok.com/@example-school', 'www.example.com/school', 'HTTPS://example.invalid/links',
        ])])->assertRedirect(self::CONTACT)->assertSessionHasNoErrors();
        $stored = DB::table('invoice_print_contacts')->where('scope', 'school')->value('profile');
        $this->assertSame([
            'https://tiktok.com/@example-school', 'https://www.example.com/school', 'https://example.invalid/links',
        ], json_decode($stored, true)['social_links']);

        foreach (['http://example.invalid/account', '@example-school', 'www.', 'https://user:pw@example.invalid/account',
            'example.invalid/'.str_repeat('a', 137), 'example.invalid/a other.invalid/b'] as $invalid) {
            $this->post(self::CONTACT, [...$form, 'social_links' => $invalid])->assertSessionHasErrors('social_links');
        }
        $this->post(self::CONTACT, [...$form, 'social_links' => implode("\n", array_map(fn ($i) => 'example.invalid/'.$i, range(1, 5)))])
            ->assertSessionHasErrors('print_contact');
        $this->assertSame($stored, DB::table('invoice_print_contacts')->where('scope', 'school')->value('profile'));
    }

    public function test_only_a_scoped_super_admin_can_manage_profiles(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->get(self::CONTACT)->assertRedirect('/admin/login');
        $this->post(self::CONTACT, ['print_branch_id' => 1])->assertRedirect('/admin/login');
        $this->withSession(['admin_user_id' => $this->user('accountant')->id]);
        $this->get(self::CONTACT)->assertForbidden();
        $this->post(self::CONTACT, ['print_branch_id' => 1])->assertForbidden();
        $admin = $this->user('admin');
        $this->withSession(['admin_user_id' => $admin->id]);
        $this->get('/admin/institution')->assertOk()->assertSee(self::CONTACT, false);
        $this->get(self::CONTACT)->assertOk()->assertSee('بيانات المدرسة الافتراضية');
        $this->post(self::CONTACT, ['print_branch_id' => 1, 'phones' => 'Test abc'])
            ->assertSessionHasErrors('phones');
        $this->post(self::CONTACT, ['print_branch_id' => 1, 'social_links' => 'http://example.invalid/'])
            ->assertSessionHasErrors('social_links');
        $this->post(self::CONTACT, ['address' => 'wrong scope'])->assertSessionHasErrors('print_branch_id');
        $this->assertDatabaseCount('invoice_print_contacts', 0);

        DB::table('users')->where('id', $admin->id)->update(['branch_id' => 1]);
        $this->get(self::CONTACT)->assertOk()->assertDontSee('بيانات المدرسة الافتراضية');
        $this->get(self::CONTACT.'?print_branch_id=2')->assertForbidden();
        $this->post(self::CONTACT, ['print_branch_id' => 2])->assertForbidden();
        $this->post(self::CONTACT, ['print_branch_id' => ''])->assertForbidden();
        $this->post(self::CONTACT, ['print_branch_id' => 1, 'address' => 'Authorized branch address'])
            ->assertRedirect(self::CONTACT.'?print_branch_id=1');
        $this->assertDatabaseHas('invoice_print_contacts', ['scope' => 'branch:1', 'branch_id' => 1]);

        $log = DB::table('audit_logs')->where('action', 'invoice_print_contact_updated')->first();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame(1, $log->branch_id);
        $this->assertSame(['scope' => 'branch:1'], json_decode($log->payload, true));
    }

    public function test_invoice_lists_get_print_profile_by_invoice_branch_and_do_not_leak_other_households(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->withSession(['admin_user_id' => $this->user('admin')->id]);
        $this->post(self::CONTACT, [
            'print_branch_id' => '', 'address' => 'School address QA',
            'phones' => "+249 000 001\n+249 000 002", 'social_links' => 'https://example.invalid/school',
        ])->assertRedirect(self::CONTACT);
        $this->post(self::CONTACT, [
            'print_branch_id' => 1, 'address' => 'Branch one address QA',
            'phones' => '', 'social_links' => "https://example.invalid/branch-one\nhttps://example.invalid/branch-one",
        ])->assertRedirect(self::CONTACT.'?print_branch_id=1');
        $this->post(self::CONTACT, [
            'print_branch_id' => 2, 'address' => 'Branch two secret marker QA',
        ])->assertRedirect(self::CONTACT.'?print_branch_id=2');
        $this->get(self::CONTACT.'?print_branch_id=1')->assertOk()
            ->assertSee('Branch one address QA')->assertDontSee('Branch two secret marker QA');

        $id = $this->invoiceRow('QA-LEGACY-1', 1, 1);
        $otherStudent = DB::table('students')->insertGetId([
            'branch_id' => 2, 'academic_code' => 'QA-OTHER-HOUSEHOLD',
            'full_name' => 'Unrelated student', 'grade_level' => 'الثالث الثانوي',
        ]);
        $this->invoiceRow('QA-OTHER-2', 2, $otherStudent);
        $expected = [
            'address' => 'Branch one address QA',
            'phones' => ['+249 000 001', '+249 000 002'],
            'social_links' => ['https://example.invalid/branch-one'],
        ];
        $this->withToken($this->token('accountant'))->getJson('/api/v1/invoices')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.issued_by_name', null)->assertJsonPath('data.0.print_lines', [])
            ->assertJsonPath('data.0.print_contact', $expected)
            ->assertDontSee('Branch two secret marker QA');
        $this->withToken($this->token('guardian'))->getJson('/api/v1/portal/overview')->assertOk()
            ->assertJsonCount(1, 'invoices')->assertJsonPath('invoices.0.id', $id)
            ->assertJsonPath('invoices.0.issued_by_name', null)->assertJsonPath('invoices.0.print_lines', [])
            ->assertJsonPath('invoices.0.print_contact', $expected)
            ->assertDontSee('QA-OTHER-2')->assertDontSee('Branch two secret marker QA');

        // Clearing all branch fields inherits the three school defaults.
        $this->post(self::CONTACT, ['print_branch_id' => 1])->assertRedirect(self::CONTACT.'?print_branch_id=1');
        $legacy = InvoicePrintMetadata::attach(collect([DB::table('invoices')->find($id)]))->first();
        $this->assertSame('School address QA', $legacy->print_contact['address']);
        $this->assertSame(['https://example.invalid/school'], $legacy->print_contact['social_links']);
        $this->assertNull($legacy->issued_by_name);
    }

    public function test_fee_lines_are_captured_once_and_do_not_rebuild_from_current_fees(): void
    {
        $this->seed(InitialErpSeeder::class);
        $fees = DB::table('fee_structures')->where('branch_id', 1)->where('grade_level', 'الثالث الثانوي');
        $fees->update(['tuition_amount' => '200.00', 'transport_fee' => '25.40']);
        DB::table('students')->where('id', 1)->update(['sibling_discount_percent' => 5]);
        DB::table('financial_settings')->insert(['branch_id' => 1, 'tax_vat_percent' => 10]);
        $this->withToken($this->token('accountant'));
        $withTransport = $this->postJson('/api/v1/invoices', ['student_id' => 1, 'include_transport' => true])
            ->assertCreated()->assertJsonPath('net_amount', 236.94)->json('id');
        $expected = [
            ['kind' => 'tuition', 'amount' => '200.00'],
            ['kind' => 'transport', 'amount' => '25.40'],
            ['kind' => 'vat', 'amount' => '21.54'],
        ];
        $record = DB::table('invoices')->find($withTransport);
        $this->assertSame($expected, json_decode($record->print_lines, true));
        $this->assertEquals(246.94, $record->gross_amount);
        $this->assertEquals(10.00, $record->discount_amount);
        $this->assertEquals(0, $record->paid_amount);

        $fees->update(['tuition_amount' => '125.25', 'transport_fee' => '1.00']);
        DB::table('financial_settings')->where('branch_id', 1)->update(['tax_vat_percent' => 0]);
        $this->postJson('/api/v1/invoices', [
            'student_id' => 1, 'include_transport' => false,
            'print_lines' => [['kind' => 'tuition', 'amount' => '0.01']],
        ])->assertCreated();
        $new = [['kind' => 'tuition', 'amount' => '125.25']];
        $this->getJson('/api/v1/invoices')->assertOk()
            ->assertJsonPath('data.0.print_lines', $new)
            ->assertJsonPath('data.1.id', $withTransport)->assertJsonPath('data.1.print_lines', $expected);
        $this->withToken($this->token('guardian'))->getJson('/api/v1/portal/overview')->assertOk()
            ->assertJsonPath('invoices.0.print_lines', $new)->assertJsonPath('invoices.1.print_lines', $expected);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_standard_and_extra_fee_invoices_snapshot_the_authenticated_issuer(): void
    {
        $this->seed(InitialErpSeeder::class);
        $accountant = $this->user('accountant');
        $standard = $this->withToken($this->token('accountant'))->postJson('/api/v1/invoices', [
            'student_id' => 1, 'issued_by_name' => 'Not the authenticated issuer',
        ])->assertCreated()->json('id');
        DB::table('users')->where('id', $accountant->id)->update(['name' => 'Renamed later']);
        $this->assertDatabaseHas('invoices', ['id' => $standard, 'issued_by_name' => $accountant->name]);

        $finance = $this->user('finance');
        $input = [
            'amount' => '20.10', 'academic_year' => '2026-2027', 'currency_code' => 'SDG',
            'reason' => 'Extra fee QA', 'request_key' => (string) Str::uuid(), 'issued_by_name' => 'Not the authenticated issuer',
        ];
        $this->withToken($this->token('finance'))->withHeader('X-Branch-Id', '1')
            ->postJson('/api/v1/students/1/additional-fee-invoices', $input)->assertCreated()
            ->assertJsonPath('data.issued_by_name', $finance->name);
        DB::table('users')->where('id', $finance->id)->update(['name' => 'Finance renamed later']);
        $this->postJson('/api/v1/students/1/additional-fee-invoices', $input)->assertOk()
            ->assertJsonPath('data.issued_by_name', $finance->name);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('payments', 0);
        $this->withToken($this->token('guardian'))->getJson('/api/v1/portal/overview')->assertOk()
            ->assertJsonPath('invoices.0.issued_by_name', $finance->name)
            ->assertJsonPath('invoices.0.print_lines', [['kind' => 'additional_fee', 'amount' => '20.10']])
            ->assertDontSee('Extra fee QA')
            ->assertJsonPath('invoices.1.issued_by_name', $accountant->name);
    }
}
