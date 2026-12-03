<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CommercialLicensingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.provider.master_key' => 'test-provider-master-secret']);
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

    public function test_provider_can_apply_starter_plan_and_enforce_demo_branch_and_student_limits(): void
    {
        $this->seed(InitialErpSeeder::class);
        $adminToken = $this->loginAs('admin@madar.edu');

        // Apply starter preset: feature-only licensing (unlimited branches/students, ai_assistant=false)
        $res = $this->withHeaders(['X-Provider-Key' => 'test-provider-master-secret'])
            ->postJson('/api/v1/provider/features', [
                'plan_name' => 'starter',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('license.plan_name', 'starter')
            ->assertJsonPath('license.max_branches', null)
            ->assertJsonPath('license.max_students', null)
            ->assertJsonPath('addon_features.ai_assistant', false)
            ->assertJsonPath('addon_features.ai_visual_studio', false);

        // Apply demo preset: max_branches=2, max_students=30
        $this->withHeaders(['X-Provider-Key' => 'test-provider-master-secret'])
            ->postJson('/api/v1/provider/features', [
                'plan_name' => 'demo',
            ])->assertStatus(200)
            ->assertJsonPath('license.max_branches', 2)
            ->assertJsonPath('license.max_students', 30);

        // Enforce explicit branch limit (max_branches = current count) -> creating a new branch is blocked (403)
        $currentBranches = max(1, DB::table('branches')->count());
        $this->withHeaders(['X-Provider-Key' => 'test-provider-master-secret'])
            ->postJson('/api/v1/provider/features', [
                'max_branches' => $currentBranches,
            ])->assertStatus(200);

        $this->withToken($adminToken)->postJson('/api/v1/branches', [
            'name' => 'فرع إضافي مرفوض',
            'code' => 'BR-99',
            'city' => 'الخرطوم',
            'country' => 'السودان',
            'currency_code' => 'SDG',
        ])->assertStatus(403);

        // Set max_students to current student count -> admitting a new student should be blocked (403)
        $currentStudents = DB::table('students')->count();
        $this->withHeaders(['X-Provider-Key' => 'test-provider-master-secret'])
            ->postJson('/api/v1/provider/features', [
                'max_students' => max(1, $currentStudents),
            ])->assertStatus(200);

        $branchId = (int) DB::table('branches')->value('id');
        $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => $branchId,
            'full_name' => 'طالب اختبار تجاوز الحد',
            'grade_level' => 'الصف الأول',
            'guardian_national_id' => '9988776655',
            'guardian_name' => 'ولي أمر اختبار',
        ])->assertStatus(403);
    }

    public function test_expired_license_blocks_new_branches_and_students_and_auth_returns_license_summary(): void
    {
        $this->seed(InitialErpSeeder::class);
        $adminToken = $this->loginAs('admin@madar.edu');

        $this->withHeaders(['X-Provider-Key' => 'test-provider-master-secret'])
            ->postJson('/api/v1/provider/features', [
                'plan_name' => 'enterprise',
                'license_expires_at' => '2020-01-01',
            ])->assertStatus(200);

        // Auth /me returns institution.license with is_expired = true
        $this->withToken($adminToken)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('institution.license.plan_name', 'enterprise')
            ->assertJsonPath('institution.license.is_expired', true);

        // Expired license blocks creating branches even on enterprise plan
        $this->withToken($adminToken)->postJson('/api/v1/branches', [
            'name' => 'فرع بعد الانتهاء',
            'code' => 'BR-EXP',
            'city' => 'الخرطوم',
            'country' => 'السودان',
            'currency_code' => 'SDG',
        ])->assertStatus(403);

        // CLI command erp:provision-addons clears expiry & sets unlimited
        $this->artisan('erp:provision-addons', [
            '--plan' => 'enterprise',
            '--max-branches' => 0,
            '--max-students' => 0,
            '--expires' => 'none',
        ])->assertExitCode(0);

        $this->withToken($adminToken)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('institution.license.is_expired', false)
            ->assertJsonPath('institution.license.max_branches', null);
    }

    public function test_provider_console_preset_action_applies_academic_plan(): void
    {
        $this->seed(InitialErpSeeder::class);

        $this->withSession(['provider_console_authenticated' => true])
            ->post('/provider/console/save', [
                'preset_action' => 'academic',
            ])
            ->assertRedirect('/provider/console');

        $row = DB::table('institution_settings')->first();
        $this->assertSame('academic', $row->plan_name);
        $this->assertNull($row->max_branches);
        $this->assertNull($row->max_students);
    }

    public function test_landing_page_gmail_otp_demo_and_setup_wizard_and_sudanese_visual_pack(): void
    {
        $this->seed(InitialErpSeeder::class);

        // 1. Landing page loads cleanly
        $this->get('/')->assertStatus(200)->assertSee('مدار');

        // 2. Demo OTP rejects non-gmail emails
        $this->post('/demo/request-otp', ['gmail' => 'user@yahoo.com'])
            ->assertRedirect()
            ->assertSessionHas('error_msg');

        // 3. Sudanese Visual Pack CLI imports into seeded course
        $courseId = (int) DB::table('courses')->value('id');
        if ($courseId > 0) {
            $this->artisan('erp:import-visual-pack', [
                '--pack' => 'sd_science_g8_cell_circulation',
                '--course-id' => $courseId,
            ])->assertExitCode(0);
            $this->assertGreaterThan(0, DB::table('lesson_visual_assets')->where('course_id', $courseId)->count());
        }

        // 4. Web Setup Wizard saves institution branding
        $adminUser = DB::table('users')->where('role', 'super_admin')->first();
        $this->withSession(['admin_user_id' => $adminUser->id])
            ->post('/setup', [
                'institution_name' => 'مدارس النيل السودانية',
                'exam_header_subtitle' => 'لجنة الامتحانات',
            ])->assertRedirect('/admin');

        $this->assertSame('مدارس النيل السودانية', DB::table('institution_settings')->value('institution_name'));
        $this->assertTrue((bool) DB::table('institution_settings')->value('setup_completed'));
    }
}
