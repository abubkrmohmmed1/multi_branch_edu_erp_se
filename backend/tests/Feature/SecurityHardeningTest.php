<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email, string $password = 'password123'): string
    {
        $res = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
        $res->assertOk();

        return $res->json('token');
    }

    public function test_guardian_and_student_cannot_access_academic_catalog_or_branch_payment_notices(): void
    {
        $this->seed();

        $adminToken = $this->loginAs('admin@madar.edu');

        $admitRes = $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => 1,
            'full_name' => 'ليلى عمر حسن',
            'grade_level' => 'الأول الابتدائي',
            'guardian_national_id' => '9988776655',
            'guardian_name' => 'عمر حسن',
            'guardian_phone' => '0911223344',
            'academic_year' => '2026-2027',
        ]);
        $admitRes->assertCreated();

        $gEmail = $admitRes->json('portal_accounts.guardian.email');
        $gPass = $admitRes->json('portal_accounts.guardian.temporary_password');
        $sEmail = $admitRes->json('portal_accounts.student.email');
        $sPass = $admitRes->json('portal_accounts.student.temporary_password');

        $guardianToken = $this->loginAs($gEmail, $gPass);
        $studentToken = $this->loginAs($sEmail, $sPass);

        $this->withToken($guardianToken)->getJson('/api/v1/academic-catalog')->assertStatus(403);
        $this->withToken($studentToken)->getJson('/api/v1/academic-catalog')->assertStatus(403);
        $this->withToken($guardianToken)->getJson('/api/v1/payment-notices')->assertStatus(403);
    }

    public function test_portal_addon_flags_enforce_guardian_and_student_portal_access(): void
    {
        $this->seed();

        $adminToken = $this->loginAs('admin@madar.edu');
        $admitRes = $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => 1,
            'full_name' => 'يوسف طارق علي',
            'grade_level' => 'الثاني الابتدائي',
            'guardian_national_id' => '5544332211',
            'guardian_name' => 'طارق علي',
            'guardian_phone' => '0999887766',
            'academic_year' => '2026-2027',
        ]);
        $admitRes->assertCreated();

        $guardianToken = $this->loginAs(
            $admitRes->json('portal_accounts.guardian.email'),
            $admitRes->json('portal_accounts.guardian.temporary_password')
        );
        $studentToken = $this->loginAs(
            $admitRes->json('portal_accounts.student.email'),
            $admitRes->json('portal_accounts.student.temporary_password')
        );

        config()->set('services.provider.master_key', 'test-provider-secret');
        $this->withHeaders(['X-Provider-Key' => 'test-provider-secret'])
            ->postJson('/api/v1/provider/features', [
                'addon_features' => [
                    'guardian_portal' => false,
                    'student_portal' => false,
                ],
            ])
            ->assertOk();

        $this->withToken($guardianToken)->getJson('/api/v1/portal/overview')->assertStatus(403);
        $this->withToken($studentToken)->getJson('/api/v1/portal/overview')->assertStatus(403);
    }

    public function test_cross_branch_grade_and_custody_idor_are_rejected_and_password_change_revokes_other_tokens(): void
    {
        $this->seed();

        $adminToken = $this->loginAs('admin@madar.edu');

        $studentB2 = $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => 2,
            'full_name' => 'سارة أحمد محمد',
            'grade_level' => 'الثالث الابتدائي',
            'guardian_national_id' => '7766554433',
            'guardian_name' => 'أحمد محمد',
            'guardian_phone' => '0922334455',
            'academic_year' => '2026-2027',
        ])->assertCreated();

        $examB1 = $this->withToken($adminToken)->postJson('/api/v1/exams', [
            'branch_id' => 1,
            'title' => 'اختبار شهري',
            'grade_level' => 'الثالث الابتدائي',
            'exam_date' => '2026-12-10',
            'max_score' => 100,
        ])->assertCreated();

        $this->withToken($adminToken)->postJson('/api/v1/exams/' . $examB1->json('id') . '/grades', [
            'student_id' => $studentB2->json('student_id'),
            'subject_name' => 'الرياضيات',
            'score' => 88,
        ])->assertStatus(422);

        $empB2 = $this->withToken($adminToken)->postJson('/api/v1/employees', [
            'branch_id' => 2,
            'full_name' => 'موظف فرع 2',
            'job_title' => 'معلم',
            'role' => 'teacher',
            'create_login' => true,
            'contract_type' => 'full_time',
            'hire_date' => '2026-09-01',
            'basic_salary' => 1000,
            'currency_code' => 'SDG',
            'email' => 'emp.b2@madar.edu',
        ])->assertCreated();

        $this->withToken($adminToken)->postJson('/api/v1/inventory/custodies', [
            'branch_id' => 1,
            'employee_id' => $empB2->json('id'),
            'asset_name' => 'جهاز لوحي',
            'assigned_date' => '2026-12-01',
        ])->assertStatus(422);

        // Create two tokens for the employee, change password with token2, verify token1 is revoked
        $invite = $empB2->json('invitation_code');
        $empToken1 = $this->loginAs('emp.b2@madar.edu', $invite);
        $empToken2 = $this->loginAs('emp.b2@madar.edu', $invite);

        $this->withToken($empToken2)->postJson('/api/v1/auth/change-password', [
            'current_password' => $invite,
            'new_password' => 'StrongPass99',
            'new_password_confirmation' => 'StrongPass99',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($empToken1)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->withToken($empToken2)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_student_ai_failure_refunds_quota_portably(): void
    {
        $this->seed();

        $adminToken = $this->loginAs('admin@madar.edu');
        $admitRes = $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => 1,
            'full_name' => 'أنس خالد إبراهيم',
            'grade_level' => 'الثالث الثانوي',
            'guardian_national_id' => '1122009988',
            'guardian_name' => 'خالد إبراهيم',
            'guardian_phone' => '0912009988',
            'academic_year' => '2026-2027',
        ])->assertCreated();

        $courseRes = $this->withToken($adminToken)->postJson('/api/v1/courses', [
            'branch_id' => 1,
            'grade_level' => 'الثالث الثانوي',
            'subject_name' => 'الكيمياء',
            'teacher_name' => 'أ. خالد',
        ])->assertCreated();

        $lessonRes = $this->withToken($adminToken)->postJson('/api/v1/courses/' . $courseRes->json('id') . '/lessons', [
            'title' => 'الروابط الكيميائية',
            'content_summary' => 'شرح الروابط الأيونية والتساهمية.',
            'lesson_order' => 1,
        ])->assertCreated();

        config()->set('services.gemini.api_key', 'fake-key');
        config()->set('services.provider.master_key', 'test-provider-secret');
        $this->withHeaders(['X-Provider-Key' => 'test-provider-secret'])
            ->postJson('/api/v1/provider/features', ['addon_features' => ['ai_assistant' => true]])
            ->assertOk();

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'upstream down'], 500),
        ]);

        $studentToken = $this->loginAs(
            $admitRes->json('portal_accounts.student.email'),
            $admitRes->json('portal_accounts.student.temporary_password')
        );

        $this->withToken($studentToken)->postJson('/api/v1/portal/lessons/' . $lessonRes->json('id') . '/ai-study', [
            'action_type' => 'ask_question',
            'question' => 'اشرح الرابطة التساهمية',
        ])->assertStatus(502);

        $usage = DB::table('ai_monthly_usages')->where('usage_month', now()->format('Y-m'))->first();
        $this->assertNotNull($usage);
        $this->assertSame(0, (int) $usage->requests_used);
        $this->assertSame(0, (int) $usage->tokens_used);
    }
}
