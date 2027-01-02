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
            DB::table('branches')->insert(['id' => $id, 'code' => 'B' . $id, 'name' => "فرع $id", 'city' => 'الخرطوم', 'is_active' => true, 'currency_code' => 'SDG']);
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

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'roles-accountant@madar.edu',
            'password' => 'password123',
        ])->assertOk();

        // الواجهة الافتراضية هي الدور الأساسي (المحاسب).
        $this->assertSame('accountant', $login->json('user.active_role'));
        $this->assertContains('invoices.manage', $login->json('user.permissions'), 'الدور الأساسي لازم يفضل شغال');
        $this->assertContains('exam_office', $login->json('user.roles'), 'الدور المسند لازم يبان في قائمة التبديل');

        // وواجهة مكتب الامتحانات بتفتح صلاحياتها بالقائمة دي.
        $office = $this->withToken($login->json('token'))->withHeader('X-Active-Role', 'exam_office')
            ->getJson('/api/v1/auth/me')->assertOk();
        $this->assertContains('exams.results_publish', $office->json('user.permissions'), 'صلاحية مكتب الامتحانات لازم تتاح بالتبديل');
        $this->assertContains('students.view', $office->json('user.permissions'), 'مكتب الامتحانات بيحتاج قوائم الطلاب');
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

    public function test_creating_an_account_for_a_missing_role_covers_it(): void
    {
        $branch = $this->branch(4);
        $admin = $this->staff('super_admin', null, 'roles-admin7@madar.edu');
        $roles = app(StaffRoles::class);
        $this->assertContains('مكتب الامتحانات', $roles->missingCoreRoles($branch));

        $this->web($admin);
        $this->post('/admin/staff-roles/assign-new', [
            'branch_id' => $branch,
            'name' => 'مسؤول مكتب الامتحانات',
            'email' => 'new-office@madar.edu',
            'role_code' => 'exam_office',
        ])->assertRedirect();

        $created = DB::table('users')->where('email', 'new-office@madar.edu')->first();
        $this->assertNotNull($created);
        $this->assertSame('exam_office', $created->role);
        $this->assertSame($branch, (int) $created->branch_id);
        $this->assertTrue((bool) $created->must_change_password, 'الحساب الجديد لازم يبدأ بدعوة وتغيير كلمة مرور');
        $this->assertDatabaseHas('staff_role_assignments', ['user_id' => $created->id, 'role_code' => 'exam_office', 'branch_id' => $branch]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff_account_created_for_role', 'entity_id' => $created->id]);
        $this->assertNotContains('مكتب الامتحانات', $roles->missingCoreRoles($branch));
    }

    public function test_general_director_can_cover_a_missing_role_himself(): void
    {
        $branch = $this->branch(5);
        $admin = $this->staff('super_admin', null, 'roles-admin8@madar.edu');
        $roles = app(StaffRoles::class);

        $this->web($admin);
        $this->post('/admin/staff-roles/assign-self', [
            'branch_id' => $branch,
            'role_code' => 'exam_office',
        ])->assertRedirect();

        $this->assertDatabaseHas('staff_role_assignments', ['user_id' => $admin, 'role_code' => 'exam_office', 'branch_id' => $branch]);
        $this->assertNotContains('مكتب الامتحانات', $roles->missingCoreRoles($branch));
    }

    public function test_results_workflow_cannot_start_while_a_core_role_has_no_named_holder(): void
    {
        $branch = $this->branch(6);
        $admin = $this->staff('super_admin', null, 'roles-admin9@madar.edu');
        $this->academicFrame($branch);

        $this->web($admin);
        $response = $this->post('/admin/supervisor-sections/workflow', [
            'branch' => $branch,
            'enabled' => 1,
            'confirm' => 1,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('enabled');
        $messages = implode(' ', session('errors')->get('enabled'));
        $this->assertStringContainsString('الأدوار الأساسية ناقصة', $messages);
        $this->assertDatabaseMissing('academic_results_workflows', ['branch_id' => $branch]);
    }

    private function academicFrame(int $branch): void
    {
        DB::table('academic_years')->insertOrIgnore(['name' => '2026-2027']);
        $year = (int) DB::table('academic_years')->where('name', '2026-2027')->value('id');
        $branchYear = DB::table('academic_branch_years')->insertGetId([
            'year_id' => $year,
            'branch_id' => $branch,
            'starts_on' => '2026-09-01',
            'ends_on' => '2027-06-15',
            'state' => 'active',
        ]);
        DB::table('academic_active_years')->insert(['branch_id' => $branch, 'branch_year_id' => $branchYear]);
        $grade = DB::table('grade_levels')->insertGetId([
            'branch_id' => $branch,
            'name' => 'صف تغطية ' . $branch,
            'stage' => 'عام',
            'is_active' => true,
        ]);
        DB::table('academic_sections')->insertGetId([
            'branch_year_id' => $branchYear,
            'grade_id' => $grade,
            'name' => 'أ',
        ]);
    }

    public function test_switching_the_active_role_changes_permissions_and_audit_attribution(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'switch-admin@madar.edu');
        $accountant = $this->staff('accountant', $branch, 'switch-accountant@madar.edu');
        app(StaffRoles::class)->assign(request(), DB::table('users')->where('id', $admin)->first(), $accountant, $branch, 'exam_office');

        $login = $this->postJson('/api/v1/auth/login', ['email' => 'switch-accountant@madar.edu', 'password' => 'password123'])->assertOk();
        $this->assertSame('accountant', $login->json('user.active_role'));
        $this->assertContains('invoices.manage', $login->json('user.permissions'));
        $this->assertNotContains('exams.results_publish', $login->json('user.permissions'));

        $token = $login->json('token');
        $switched = $this->withToken($token)->withHeader('X-Active-Role', 'exam_office')->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('exam_office', $switched->json('user.active_role'));
        $this->assertContains('exams.results_publish', $switched->json('user.permissions'));
        $this->assertContains('students.view', $switched->json('user.permissions'));
        $this->assertNotContains('invoices.manage', $switched->json('user.permissions'));

        $this->withToken($token)->withHeader('X-Active-Role', 'exam_office')
            ->postJson('/api/v1/auth/active-role', ['role' => 'exam_office'])
            ->assertOk()
            ->assertJsonPath('active_role', 'exam_office');

        $this->assertDatabaseHas('audit_logs', ['action' => 'active_role_switched', 'actor_role' => 'exam_office']);

        $this->withToken($token)->postJson('/api/v1/auth/active-role', ['role' => 'branch_director'])->assertForbidden();

        // دور غير مسند في الهيدر بيرجع للدور الأساسي بدل ما يتقبل.
        $fallback = $this->withToken($token)->withHeader('X-Active-Role', 'branch_director')->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('accountant', $fallback->json('user.active_role'));
    }

    public function test_teacher_with_a_second_role_is_not_locked_in_the_teacher_session(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'switch-admin2@madar.edu');
        $teacher = $this->staff('teacher', $branch, 'switch-teacher@madar.edu');
        app(StaffRoles::class)->assign(request(), DB::table('users')->where('id', $admin)->first(), $teacher, $branch, 'exam_office');

        $token = $this->postJson('/api/v1/auth/login', ['email' => 'switch-teacher@madar.edu', 'password' => 'password123'])
            ->assertOk()->json('token');

        // الواجهة الافتراضية لسه المعلم: رد مختصر بدون المؤسسة.
        $teacherView = $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('teacher', $teacherView->json('user.active_role'));
        $this->assertNull($teacherView->json('institution'));

        // بعد التبديل لواجهة مكتب الامتحانات الحساب ما بيفضل محدود.
        $officeView = $this->withToken($token)->withHeader('X-Active-Role', 'exam_office')->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('exam_office', $officeView->json('user.active_role'));
        $this->assertContains('exams.results_publish', $officeView->json('user.permissions'));
        $this->assertNotNull($officeView->json('institution'));
    }

    public function test_web_session_role_switch_changes_access_and_is_audited(): void
    {
        $branch = $this->branch();
        $director = $this->staff('branch_director', $branch, 'switch-director@madar.edu');
        app(StaffRoles::class)->syncFromPrimaryRole(true);
        app(StaffRoles::class)->assign(request(), DB::table('users')->where('id', $director)->first(), $director, $branch, 'teacher');

        $this->web($director);
        $this->get('/admin/staff-roles')->assertOk();

        $this->post('/admin/active-role', ['role' => 'teacher'])->assertRedirect();
        $this->assertSame('teacher', session('admin_active_role'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'active_role_switched', 'actor_role' => 'teacher']);
        $this->get('/admin/staff-roles')->assertForbidden();

        // السحب بيرجّع الواجهة للدور الأساسي بدل ما يفضل معلّق على دور مسحوب.
        $assignment = (int) DB::table('staff_role_assignments')->where(['user_id' => $director, 'role_code' => 'teacher'])->value('id');
        app(StaffRoles::class)->revoke(request(), DB::table('users')->where('id', $director)->first(), $assignment);
        $this->get('/admin')->assertOk();
        $this->assertSame('branch_director', session('admin_active_role'));
    }

    public function test_teacher_pages_show_the_role_switcher_for_a_second_role(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'switch-admin3@madar.edu');
        $teacher = $this->staff('teacher', $branch, 'switch-teacher3@madar.edu');
        app(StaffRoles::class)->assign(request(), DB::table('users')->where('id', $admin)->first(), $teacher, $branch, 'exam_office');

        $this->web($teacher);

        // واجهة المعلم بترندر من غير viewData، فالمبدّل لازم يتشارك معاها عشان ما يتعلقش.
        $this->get('/admin')->assertOk()
            ->assertSee('admin/active-role', false)
            ->assertSee('مكتب الامتحانات');

        $this->post('/admin/active-role', ['role' => 'exam_office'])->assertRedirect();
        $this->assertSame('exam_office', session('admin_active_role'));
        // بعد التبديل الواجهة بقت مكتب الامتحانات، والتبديل مسجّل في سجل التدقيق.
        $this->get('/admin')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'active_role_switched', 'actor_role' => 'exam_office']);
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

    public function test_assign_form_with_empty_scope_selects_saves_the_role_instead_of_failing(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin10@madar.edu');
        $office = $this->staff('exam_office', $branch, 'roles-office10@madar.edu');

        $this->web($admin);

        // الفورم بيبعت اختيار المرحلة واختيار الصف فاضيين زي ما المتصفح بيبعته،
        // والفاضي ما لازم يترفض كـ integer ويقفل الإسناد.
        $this->from('/admin/staff-roles')->post('/admin/staff-roles/assign', [
            'user_id' => $office,
            'branch_id' => $branch,
            'role_code' => 'accountant',
            'scope_type' => 'branch',
            'scope_ids' => ['', ''],
            'note' => '',
        ])->assertRedirect('/admin/staff-roles')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('staff_role_assignments', [
            'user_id' => $office,
            'branch_id' => $branch,
            'role_code' => 'accountant',
            'scope_type' => 'branch',
        ]);
    }

    public function test_stage_scope_ignores_the_empty_grade_select_and_never_records_it_as_a_stage(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin11@madar.edu');
        $accountant = $this->staff('accountant', $branch, 'roles-accountant11@madar.edu');
        $stage = DB::table('academic_stages')->insertGetId(['name' => 'مرحلة فورم الإسناد']);
        $grade = DB::table('grade_levels')->insertGetId([
            'branch_id' => $branch,
            'name' => 'صف فورم الإسناد',
            'stage' => 'عام',
            'is_active' => true,
            'academic_stage_id' => $stage,
        ]);

        $this->web($admin);
        $this->from('/admin/staff-roles')->post('/admin/staff-roles/assign', [
            'user_id' => $accountant,
            'branch_id' => $branch,
            'role_code' => 'accountant',
            'scope_type' => 'stage',
            'scope_stage_id' => $stage,
            'scope_grade_id' => '',
        ])->assertRedirect('/admin/staff-roles')->assertSessionHasNoErrors();

        $assignment = (int) DB::table('staff_role_assignments')
            ->where(['user_id' => $accountant, 'role_code' => 'accountant'])
            ->value('id');

        $this->assertSame('stage', DB::table('staff_role_assignments')->where('id', $assignment)->value('scope_type'));
        $this->assertSame(1, DB::table('staff_role_assignment_scopes')->where('assignment_id', $assignment)->count());
        $this->assertDatabaseHas('staff_role_assignment_scopes', [
            'assignment_id' => $assignment,
            'stage_id' => $stage,
            'grade_id' => null,
        ]);
        // الصف اللي في الاختيار التاني ما لازم يتسجل كمرحلة.
        $this->assertDatabaseMissing('staff_role_assignment_scopes', ['assignment_id' => $assignment, 'stage_id' => $grade]);
    }

    public function test_validation_errors_show_once_on_the_roles_page(): void
    {
        $branch = $this->branch();
        $admin = $this->staff('super_admin', null, 'roles-admin12@madar.edu');

        $this->web($admin);
        $post = $this->from('/admin/staff-roles')->post('/admin/staff-roles/assign', [
            'user_id' => '',
            'branch_id' => $branch,
            'role_code' => 'exam_office',
        ]);
        $post->assertSessionHasErrors('user_id');
        $message = $post->baseResponse->getSession()->get('errors')->first('user_id');

        $html = $this->get('/admin/staff-roles')->assertOk()->getContent();

        // اللياوت بيرندر الأخطاء، فالصفحة ما لازم تعيدها تاني.
        $this->assertSame(1, substr_count($html, $message), 'رسالة الخطأ لازم تظهر مرة واحدة بس.');
    }
}
