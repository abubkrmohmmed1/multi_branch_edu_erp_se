<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_mutations_and_auth_events_record_actor_and_details_in_audit_logs(): void
    {
        $this->seed();

        // Failed login logged
        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@madar.edu',
            'password' => 'wrong-pass',
        ])->assertStatus(401);

        $failedLog = DB::table('audit_logs')->where('action', 'auth_login_failed')->first();
        $this->assertNotNull($failedLog);
        $this->assertSame('admin@madar.edu', json_decode((string) $failedLog->payload, true)['email'] ?? null);

        // Successful login logged
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@madar.edu',
            'password' => 'password123',
        ])->assertOk();
        $token = $loginRes->json('token');

        // Any mutating API endpoint (even without manual AuditLogger call) is logged by AuditMutationMiddleware
        $this->withToken($token)->postJson('/api/v1/courses', [
            'branch_id' => 1,
            'grade_level' => 'الأول الابتدائي',
            'subject_name' => 'العلوم',
            'teacher_name' => 'أ. سلمى',
        ])->assertCreated();

        $res = $this->withToken($token)->getJson('/api/v1/audit-logs')->assertOk();
        $actions = collect($res->json('data'))->pluck('action')->all();

        $this->assertContains('auth_login_success', $actions);
        $this->assertContains('post_courses', $actions);

        $courseLog = collect($res->json('data'))->firstWhere('action', 'post_courses');
        $this->assertNotNull($courseLog['user_id']);
        $this->assertNotEmpty($courseLog['actor_name']);
        $this->assertSame('super_admin', $courseLog['actor_role']);
        $this->assertNotEmpty($courseLog['ip_address']);
    }

    public function test_audit_logs_api_and_web_admin_enforce_permissions_and_render(): void
    {
        $this->seed();

        // Teacher does not have reports.view or setup.manage -> 403
        $teacherToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'teacher@madar.edu',
            'password' => 'password123',
        ])->assertOk()->json('token');

        $this->withToken($teacherToken)->getJson('/api/v1/audit-logs')->assertStatus(403);

        // Super admin can view /admin/audit-logs
        $this->post('/admin/login', [
            'email' => 'admin@madar.edu',
            'password' => 'password123',
        ])->assertRedirect('/admin');

        $this->get('/admin/audit-logs')
            ->assertOk()
            ->assertSee('سجل المراجعة والتدقيق')
            ->assertSee('admin_web_login_success');
    }
}
