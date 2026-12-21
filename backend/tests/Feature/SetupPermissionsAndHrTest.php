<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SetupPermissionsAndHrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function loginAs(string $email): string
    {
        $res = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ]);
        $res->assertStatus(200);
        return $res->json('token');
    }

    public function test_branch_director_supervisory_role_cannot_create_invoices_directly(): void
    {
        $this->seed(InitialErpSeeder::class);
        $directorToken = $this->loginAs('khartoum@madar.edu');

        // Supervisory role can view invoices and branch reports, but cannot issue invoices directly by default
        $this->withToken($directorToken)->getJson('/api/v1/invoices')->assertStatus(200);
        $this->withToken($directorToken)->postJson('/api/v1/invoices', ['student_id' => 1])->assertStatus(403);
    }

    public function test_institution_setup_toggles_addon_features_and_customizes_role_permissions(): void
    {
        $this->seed(InitialErpSeeder::class);
        $adminToken = $this->loginAs('admin@madar.edu');

        // School admin CANNOT toggle add-on modules directly -> 403
        $status = $this->withToken($adminToken)->getJson('/api/v1/setup/status')->assertStatus(200);
        $addons = $status->json('addon_features');
        $addons['transport'] = false;

        $this->withToken($adminToken)->postJson('/api/v1/setup/configure', [
            'institution_name' => 'مدارس النور السودانية',
            'addon_features' => $addons,
        ])->assertStatus(403);

        // School admin CAN configure institution branding & uploaded base64 header logo
        $pngB64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->withToken($adminToken)->postJson('/api/v1/setup/configure', [
            'institution_name' => 'مدارس النور السودانية',
            'logo_url' => $pngB64,
            'exam_header_subtitle' => 'لجنة الامتحانات الموحدة',
        ])->assertStatus(200);

        // Public branding endpoint exposes institution name & uploaded logo for login screens
        $this->getJson('/api/v1/branding')
            ->assertStatus(200)
            ->assertJsonPath('institution_name', 'مدارس النور السودانية')
            ->assertJsonPath('logo_url', $pngB64);

        // Provider endpoint without valid key -> 403
        config(['services.provider.master_key' => 'test-provider-master-secret']);
        $this->postJson('/api/v1/provider/features', ['addon_features' => $addons])->assertStatus(403);

        // Service Provider WITH valid key CAN disable 'transport'
        $this->withHeader('X-Provider-Key', 'test-provider-master-secret')
            ->postJson('/api/v1/provider/features', ['addon_features' => $addons])
            ->assertStatus(200);

        // Transport route is now blocked (403) because the provider disabled the add-on, AND hidden from admin status
        $this->withToken($adminToken)->getJson('/api/v1/transport-routes')->assertStatus(403);
        $afterDisable = $this->withToken($adminToken)->getJson('/api/v1/setup/status')->assertStatus(200);
        $this->assertArrayNotHasKey('transport', $afterDisable->json('addon_features'));

        // External Provider Web Console works with PROVIDER_MASTER_KEY
        $this->post('/provider/console/login', ['provider_key' => 'test-provider-master-secret'])
            ->assertRedirect('/provider/console');
        $this->get('/provider/console')->assertStatus(200);

        // Customize branch_director permissions to allow 'invoices.manage'
        $this->withToken($adminToken)->putJson('/api/v1/roles/branch_director', [
            'permissions' => ['branches.view', 'invoices.view', 'invoices.manage', 'reports.view'],
        ])->assertStatus(200);

        // Verify role edit persisted cleanly and was NOT overwritten by ensureDefaultsSeeded
        $refetchedRoles = collect($this->withToken($adminToken)->getJson('/api/v1/setup/status')->json('roles'));
        $directorRole = $refetchedRoles->firstWhere('code', 'branch_director');
        $this->assertContains('invoices.manage', $directorRole['permissions']);

        $directorToken = $this->loginAs('khartoum@madar.edu');
        $this->withToken($directorToken)->postJson('/api/v1/invoices', ['student_id' => 1])->assertStatus(201);
    }

    public function test_hr_payroll_inventory_and_custody_workflows(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(11, 0));
        $this->seed(InitialErpSeeder::class);
        $hrToken = $this->loginAs('hr@madar.edu');
        $adminToken = $this->loginAs('admin@madar.edu');
        $teacherToken = $this->loginAs('teacher@madar.edu');

        $empRes = $this->withToken($hrToken)->postJson('/api/v1/employees', [
            'branch_id' => 1,
            'full_name' => 'أ. ندى العلي',
            'email' => 'nada.ali@madar.edu',
            'job_title' => 'معلمة رياضيات',
            'role' => 'teacher',
            'contract_type' => 'full_time',
            'basic_salary' => 400000,
            'currency_code' => 'SDG',
            'hire_date' => '2026-09-01',
        ])->assertStatus(201);

        $empId = $empRes->json('id');
        $empCode = $empRes->json('employee_code');

        // Verify email shows in employees list
        $this->withToken($hrToken)->getJson('/api/v1/employees')
            ->assertStatus(200)
            ->assertJsonPath('data.0.email', 'nada.ali@madar.edu');

        // Strict permission separation: HR cannot manage inventory; Teacher cannot access staff barcode attendance
        $this->withToken($hrToken)->getJson('/api/v1/inventory/items')->assertStatus(403);
        $this->withToken($teacherToken)->getJson('/api/v1/employee-attendances/branch-barcode')->assertStatus(403);
        $this->withToken($teacherToken)->postJson('/api/v1/employee-attendances/scan-barcode', ['barcode' => $empCode])->assertStatus(403);

        $this->withToken($hrToken)->postJson('/api/v1/payrolls/generate', [
            'branch_id' => 1,
            'payroll_month' => '2026-11',
            'default_allowance' => 50000,
            'default_deduction' => 20000,
        ])->assertUnprocessable()->assertJsonValidationErrors('default_deduction');
        $this->assertDatabaseCount('payroll_runs', 0);
        $this->withToken($hrToken)->postJson('/api/v1/payrolls/generate', ['branch_id' => 1, 'payroll_month' => '2026-11', 'default_allowance' => 50000])
            ->assertCreated()->assertJsonPath('total_net', 450000);

        $itemId = $this->withToken($adminToken)->postJson('/api/v1/inventory/items', [
            'branch_id' => 1,
            'name' => 'حقيبة كتب',
            'category' => 'books',
            'quantity_on_hand' => 25,
            'min_threshold' => 20,
            'unit_price' => 45000,
            'currency_code' => 'SDG',
        ])->json('id');

        $this->withToken($adminToken)->postJson("/api/v1/inventory/items/{$itemId}/issue", ['quantity' => 10])
            ->assertStatus(200)
            ->assertJsonPath('is_low_stock', true);

        $custodyId = $this->withToken($adminToken)->postJson('/api/v1/inventory/custodies', [
            'branch_id' => 1,
            'employee_id' => $empId,
            'asset_name' => 'حاسوب محمول',
            'assigned_date' => '2026-11-30',
        ])->assertStatus(201)->json('id');

        $this->withToken($adminToken)->postJson("/api/v1/inventory/custodies/{$custodyId}/return")
            ->assertStatus(200)
            ->assertJsonPath('status', 'returned');

        // Staff barcode attendance (1st scan -> check_in, 2nd scan -> check_out)
        $this->withToken($hrToken)->getJson('/api/v1/employee-attendances/branch-barcode')
            ->assertStatus(200)
            ->assertJsonPath('employees.0.email', 'nada.ali@madar.edu');

        $this->withToken($hrToken)->postJson('/api/v1/employee-attendances/scan-barcode', [
            'barcode' => $empCode,
        ])->assertStatus(201)->assertJsonPath('action', 'check_in')->assertJsonPath('method', 'barcode');

        $this->withToken($hrToken)->postJson('/api/v1/employee-attendances/scan-barcode', [
            'barcode' => $empCode,
        ])->assertStatus(201)->assertJsonPath('action', 'check_out')->assertJsonPath('method', 'barcode');

        // New staff account requires activation with its own invitation code.
        $loginEmpRes = $this->withToken($hrToken)->postJson('/api/v1/employees', [
            'branch_id' => 1,
            'full_name' => 'أ. سامي الطيب',
            'email' => 'sami.tayeb@madar.edu',
            'job_title' => 'مشرف مختبر',
            'role' => 'teacher',
            'contract_type' => 'full_time',
            'basic_salary' => 350000,
            'currency_code' => 'SDG',
            'hire_date' => '2026-09-05',
            'create_login' => true,
        ])->assertStatus(201)
            ->assertJsonMissingPath('initial_password')
            ->assertJsonPath('must_change_password', true);

        $firstLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'sami.tayeb@madar.edu',
            'password' => $loginEmpRes->json('invitation_code'),
        ])->assertStatus(200)
            ->assertJsonPath('user.must_change_password', true);

        $empToken = $firstLogin->json('token');

        $this->withToken($empToken)->postJson('/api/v1/auth/change-password', [
            'current_password' => $loginEmpRes->json('invitation_code'),
            'new_password' => 'SamiSecure#2026',
            'new_password_confirmation' => 'SamiSecure#2026',
        ])->assertStatus(200)
            ->assertJsonPath('must_change_password', false);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'sami.tayeb@madar.edu',
            'password' => 'SamiSecure#2026',
        ])->assertStatus(200)
            ->assertJsonPath('user.must_change_password', false);

        // Students list returns portal emails & resetPortalAccounts issues fresh temporary password
        $this->withToken($adminToken)->getJson('/api/v1/students')
            ->assertStatus(200)
            ->assertJsonPath('data.0.student_portal_email', 'student@madar.edu')
            ->assertJsonPath('data.0.guardian_portal_email', 'guardian@madar.edu');

        $resetRes = $this->withToken($adminToken)->postJson('/api/v1/students/1/portal-accounts', [
            'reset_passwords' => true,
        ])->assertStatus(200);

        $newStudentPwd = $resetRes->json('portal_accounts.student.temporary_password');
        $this->assertNotEmpty($newStudentPwd);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'student@madar.edu',
            'password' => $newStudentPwd,
        ])->assertStatus(200)->assertJsonPath('user.role', 'student');
    }
}
