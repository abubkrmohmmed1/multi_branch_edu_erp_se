<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminWebDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_unauthenticated_admin_redirects_to_login_and_portal_roles_are_rejected(): void
    {
        $this->seed(InitialErpSeeder::class);

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')
            ->assertStatus(200)
            ->assertSee('dir="rtl"', false)
            ->assertSee('lang="ar"', false);

        foreach (['student@madar.edu', 'guardian@madar.edu'] as $portalEmail) {
            $this->post('/admin/login', [
                'email' => $portalEmail,
                'password' => 'password123',
            ])->assertRedirect('/admin/login');

            $this->assertNull(session('admin_user_id'));
            $this->get('/admin')->assertRedirect('/admin/login');
        }
    }

    public function test_super_admin_login_renders_overview_and_all_sections(): void
    {
        $this->seed(InitialErpSeeder::class);

        $this->post('/admin/login', [
            'email' => 'admin@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        $this->assertNotNull(session('admin_user_id'));

        $this->get('/admin')
            ->assertStatus(200)
            ->assertSee('dir="rtl"', false)
            ->assertSee('#FAF7F0', false)
            ->assertSee('لوحة الإدارة التنفيذية الشاملة');

        foreach ([
            '/admin/branches',
            '/admin/finance',
            '/admin/hr',
            '/admin/courses',
            '/admin/reports',
            '/admin/institution',
        ] as $route) {
            $this->get($route)->assertStatus(200);
        }

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertNull(session('admin_user_id'));
    }

    public function test_role_scoped_sidebar_and_section_guards_hide_unauthorized_modules(): void
    {
        $this->seed(InitialErpSeeder::class);

        // Teacher without a current assignment sees the empty workspace, not legacy modules.
        $this->post('/admin/login', [
            'email' => 'teacher@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('مساحة المعلم')
            ->assertSee('لسه ما اتسند ليك أي فصل أو مادة')
            ->assertDontSee('/admin/courses', false)
            ->assertDontSee('/admin/finance', false)
            ->assertDontSee('/admin/hr', false)
            ->assertDontSee('/admin/institution', false)
            ->assertDontSee('/admin/audit-logs', false);

        $this->get('/admin/finance')->assertForbidden();
        $this->get('/admin/institution')->assertForbidden();
        $this->get('/admin/courses')->assertForbidden();
    }

    public function test_branch_isolation_and_payment_notice_approval_from_web_admin(): void
    {
        $this->seed(InitialErpSeeder::class);

        $branch2Id = (int) DB::table('branches')->where('code', 'OMD-02')->value('id');
        $guardianId = (int) DB::table('guardians')->first()->id;

        $branch2StudentId = DB::table('students')->insertGetId([
            'branch_id' => $branch2Id,
            'guardian_id' => $guardianId,
            'academic_code' => 'STU-OMD-999',
            'full_name' => 'طالب أم درمان التجريبي',
            'grade_level' => 'الأول المتوسط',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branch2InvoiceId = DB::table('invoices')->insertGetId([
            'branch_id' => $branch2Id,
            'student_id' => $branch2StudentId,
            'invoice_number' => 'INV-OMD-999',
            'academic_year' => '2026-2027',
            'gross_amount' => 500000,
            'discount_amount' => 0,
            'net_amount' => 500000,
            'paid_amount' => 0,
            'currency_code' => 'SDG',
            'status' => 'unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branch2NoticeId = DB::table('payment_notices')->insertGetId([
            'branch_id' => $branch2Id,
            'invoice_id' => $branch2InvoiceId,
            'guardian_id' => $guardianId,
            'amount' => 250000,
            'bank_name' => 'بنك الخرطوم - بنكك',
            'reference_no' => 'BNK-OMD-777',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Branch 1 accountant logs in
        $this->post('/admin/login', [
            'email' => 'accountant@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        // Branch 1 accountant cannot see branch 2 student or approve branch 2 notice
        $this->get('/admin/branches')->assertStatus(200)->assertDontSee('طالب أم درمان التجريبي');
        $this->post("/admin/payment-notices/{$branch2NoticeId}/approve")->assertStatus(403);

        // Logout and login as super_admin
        $this->post('/admin/logout');
        $this->post('/admin/login', [
            'email' => 'admin@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        // Super admin sees branch 2 student & approves branch 2 notice
        $this->get('/admin/branches')->assertStatus(200)->assertSee('طالب أم درمان التجريبي');
        $this->get('/admin/finance')->assertOk()->assertDontSee('BNK-OMD-777');
        $this->post("/admin/payment-notices/{$branch2NoticeId}/approve")->assertForbidden();
        $this->get('/admin/finance?branch_id='.$branch2Id)->assertOk()->assertSee('BNK-OMD-777');

        $this->post("/admin/payment-notices/{$branch2NoticeId}/approve")
            ->assertRedirect('/admin/finance')->assertSessionHas('error_msg');
        $this->assertDatabaseCount('payments', 0);
        $statement = DB::table('bank_statements')->insertGetId([
            'branch_id' => $branch2Id, 'bank_name' => 'بنكك', 'bank_account_ref' => 'OMD-SDG',
            'currency_code' => 'SDG', 'reference_no' => 'BNK-OMD-777',
            'amount' => '250000.00', 'transaction_date' => '2026-12-01',
        ]);
        $this->get('/admin/finance')->assertOk()->assertSee('OMD-SDG');
        $this->post("/admin/payment-notices/{$branch2NoticeId}/approve", ['statement_id' => $statement])
            ->assertRedirect('/admin/finance');

        $this->assertEquals('approved', DB::table('payment_notices')->where('id', $branch2NoticeId)->value('status'));
        $this->assertEquals('partial', DB::table('invoices')->where('id', $branch2InvoiceId)->value('status'));
        $this->assertEquals(250000.0, (float) DB::table('invoices')->where('id', $branch2InvoiceId)->value('paid_amount'));
        $receipt = DB::table('payments')->where('reference_no', 'BNK-OMD-777')->value('receipt_number');
        $this->assertNotNull($receipt);
        $move = DB::table('account_moves')->where('ref', $receipt)->value('id');
        $this->assertNotNull($move);
        $this->assertSame(2, DB::table('account_move_lines')->where('move_id', $move)->count());
        $this->assertDatabaseHas('bank_statements', ['id' => $statement, 'move_id' => $move, 'match_status' => 'matched']);
    }

    public function test_super_admin_can_create_branch_and_update_role_permissions(): void
    {
        $this->seed(InitialErpSeeder::class);

        $this->post('/admin/login', [
            'email' => 'admin@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        $this->post('/admin/branches', [
            'name' => 'فرع مدني',
            'code' => 'WDN-09',
            'city' => 'ود مدني',
            'country' => 'Sudan',
            'currency_code' => 'SDG',
        ])->assertRedirect('/admin/branches');

        $this->assertTrue(DB::table('branches')->where('code', 'WDN-09')->exists());

        $this->post('/admin/roles/branch_director', [
            'permissions' => ['branches.view', 'invoices.view', 'invoices.manage', 'reports.view'],
        ])->assertRedirect('/admin/institution');

        $perms = json_decode((string) DB::table('erp_roles')->where('code', 'branch_director')->value('permissions'), true);
        $this->assertContains('invoices.manage', $perms);
    }
}
