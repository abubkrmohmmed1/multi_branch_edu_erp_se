<?php

namespace Tests\Feature;

use App\Services\StaffRoles;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class StaffRoleAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialErpSeeder::class);
    }

    private function branch(int $id = 1): int
    {
        if (! DB::table('branches')->where('id', $id)->exists()) {
            DB::table('branches')->insert(['id' => $id, 'name' => "فرع $id", 'is_active' => true, 'currency_code' => 'SDG']);
        }

        return $id;
    }

    private function staff(string $role, ?int $branchId, string $email): int
    {
        return DB::table('users')->insertGetId([
            'name' => $role . ' ' . $email,
            'email' => $email,
            'password' => Hash::make('password123'),
            'role' => $role,
            'branch_id' => $branchId,
            'auth_version' => 1,
            'must_change_password' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function web(int $userId): void
    {
        $this->withSession(['admin_user_id' => $userId]);
    }

    public function test_admin_assigns_a_second_role_and_permissions_are_combined(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin@madar.edu');
        $accountant = $this->staff('accountant', $branch, 'roles-accountant@madar.edu');

        $this->web($admin);
        $this->post('/admin/staff-roles/assign', [
            'user_id' => $accountant,
            'branch_id' => $branch,
            'role_code' => 'exam_office',
            'scope_type' => 'branch',
        ])->assertRedirect();

        $this->assertDatabaseHas('staff_role_assignments', [
            'user_id' => $accountant,
            'branch_id' => $branch,
            'role_code' => 'exam_office',
            'scope_type' => 'branch',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff_role_assigned', 'entity_id' => $accountant]);

        $permissions = $this->postJson('/api/v1/auth/login', [
            'email' => 'roles-accountant@madar.edu',
            'password' => 'password123',
        ])->assertOk()->json('user.permissions');

        $this->assertContains('invoices.manage', $permissions, 'الدور الأساسي لازم يفضل شغال');
        $this->assertContains('exams.results_publish', $permissions, 'صلاحية مكتب الامتحانات لازم تتضاف');
        $this->assertContains('students.view', $permissions, 'مكتب الامتحانات بيحتاج قوائم الطلاب');
        $this->assertContains('exam_office', $this->postJson('/api/v1/auth/login', [
            'email' => 'roles-accountant@madar.edu',
            'password' => 'password123',
        ])->json('user.roles'));
    }

    public function test_coverage_lists_missing_core_roles_until_they_are_assigned(): void
    {
        $branch = $this->branch(3);
        $admin = $this->staff('super_admin', null, 'roles-admin2@madar.edu');
        $roles = app(StaffRoles::class);

        $before = collect($roles->coverage($branch))->firstWhere('branch_id', $branch);
        $this->assertContains('مكتب الامتحانات', $before['missing']);
        $this->assertContains('مدير الفرع', $before['missing']);

        $office = $this->staff('exam_office', $branch, 'roles-office@madar.edu');
        $roles->assign(request(), DB::table('users')->where('id', $admin)->first(), $office, $branch, 'exam_office');

        $after = collect($roles->coverage($branch))->firstWhere('branch_id', $branch);
        $this->assertNotContains('مكتب الامتحانات', $after['missing']);
        $this->assertSame([$this->staffName($office)], $after['roles']['exam_office']['holders']);

        // الدور العام (المدير المالي) بيتغطى بإسناد واحد على مستوى المؤسسة.
        $finance = $this->staff('finance_manager', null, 'roles-finance@madar.edu');
        $roles->assign(request(), DB::table('users')->where('id', $admin)->first(), $finance, null, 'finance_manager');
        $covered = collect($roles->coverage($branch))->firstWhere('branch_id', $branch);
        $this->assertNotContains('المدير المالي', $covered['missing']);
        $this->assertContains($this->staffName($finance), $covered['roles']['finance_manager']['holders']);
    }

    private function staffName(int $userId): string
    {
        return (string) DB::table('users')->where('id', $userId)->value('name');
    }

    public function test_revoke_removes_the_role_from_permissions_and_is_audited(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin3@madar.edu');
        $accountant = $this->staff('accountant', $branch, 'roles-accountant3@madar.edu');
        $roles = app(StaffRoles::class);
        $actor = DB::table('users')->where('id', $admin)->first();

        $assignmentId = $roles->assign(request(), $actor, $accountant, $branch, 'exam_office');

        $this->web($admin);
        $this->post('/admin/staff-roles/' . $assignmentId . '/revoke')->assertRedirect();

        $this->assertNotNull(DB::table('staff_role_assignments')->where('id', $assignmentId)->value('revoked_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff_role_revoked', 'entity_id' => $accountant]);

        $permissions = $this->postJson('/api/v1/auth/login', [
            'email' => 'roles-accountant3@madar.edu',
            'password' => 'password123',
        ])->assertOk()->json('user.permissions');

        $this->assertNotContains('exams.results_publish', $permissions);
        $this->assertContains('invoices.manage', $permissions);
    }

    public function test_branch_director_cannot_assign_outside_his_branch_or_hand_out_director_roles(): void
    {
        $first = $this->branch(1);
        $second = $this->branch(2);
        $director = $this->staff('branch_director', $first, 'roles-director@madar.edu');
        $teacher = $this->staff('teacher', $second, 'roles-teacher@madar.edu');
        $roles = app(StaffRoles::class);
        $actor = DB::table('users')->where('id', $director)->first();

        $this->assertFalse($roles->canAssign($actor, $second, 'teacher'));
        $this->assertFalse($roles->canAssign($actor, $first, 'branch_director'));
        $this->assertTrue($roles->canAssign($actor, $first, 'exam_office'));

        $this->web($director);
        $this->post('/admin/staff-roles/assign', [
            'user_id' => $teacher,
            'branch_id' => $second,
            'role_code' => 'teacher',
        ])->assertForbidden();
    }

    public function test_staff_without_assignment_permission_cannot_open_the_roles_page(): void
    {
        $branch = $this->branch();
        $accountant = $this->staff('accountant', $branch, 'roles-accountant5@madar.edu');

        $this->web($accountant);
        $this->get('/admin/staff-roles')->assertForbidden();
    }

    public function test_existing_staff_roles_are_backfilled_once_and_revoke_sticks(): void
    {
        $branch = $this->branch();
        $director = $this->staff('branch_director', $branch, 'roles-director6@madar.edu');
        $admin = $this->staff('super_admin', null, 'roles-admin6@madar.edu');
        $roles = app(StaffRoles::class);

        $roles->syncFromPrimaryRole(true);
        $this->assertDatabaseHas('staff_role_assignments', ['user_id' => $director, 'role_code' => 'branch_director', 'branch_id' => $branch]);

        $assignmentId = (int) DB::table('staff_role_assignments')->where('user_id', $director)->value('id');
        $roles->revoke(request(), DB::table('users')->where('id', $admin)->first(), $assignmentId);
        $roles->syncFromPrimaryRole(true);

        $this->assertSame(1, DB::table('staff_role_assignments')->where('user_id', $director)->count());
        $this->assertNotNull(DB::table('staff_role_assignments')->where('id', $assignmentId)->value('revoked_at'));
    }

    public function test_accountant_stage_scope_resolves_to_grades_and_only_finance_roles_take_it(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin4@madar.edu');
        $accountant = $this->staff('accountant', $branch, 'roles-accountant4@madar.edu');
        $teacher = $this->staff('teacher', $branch, 'roles-teacher4@madar.edu');
        $roles = app(StaffRoles::class);
        $actor = DB::table('users')->where('id', $admin)->first();

        $stage = DB::table('academic_stages')->insertGetId(['name' => 'مرحلة اختبار الإسناد']);
        DB::table('grade_levels')->insert(['branch_id' => $branch, 'name' => 'صف اختبار الإسناد', 'stage' => 'عام', 'is_active' => true, 'academic_stage_id' => $stage]);
        $grade = (int) DB::table('grade_levels')->where('academic_stage_id', $stage)->value('id');

        $roles->assign(request(), $actor, $accountant, $branch, 'accountant', 'stage', [$stage]);
        $scope = $roles->scopeFor(DB::table('users')->where('id', $accountant)->first(), 'accountant', $branch);

        $this->assertSame('stage', $scope['type']);
        $this->assertSame([$stage], $scope['stage_ids']);
        $this->assertContains($grade, $roles->gradeIdsForScope($scope));
        $this->assertSame([], $roles->gradeIdsForScope(['type' => 'branch', 'stage_ids' => [], 'grade_ids' => []]));

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $roles->assign(request(), $actor, $teacher, $branch, 'teacher', 'stage', [$stage]);
    }
}
