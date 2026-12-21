<?php

namespace Tests\Feature;

use App\Services\PermissionCatalog;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TeacherWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '/api/v1/teacher/workspace';
    private const TODAY = '2026-12-21';
    private const TEACHER = 'teacher@madar.edu';
    private const PERSONAL = 'DemoStaffPersonal25';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 12, 21)->setTime(12, 0));
        $this->seed(InitialErpSeeder::class);
    }

    private function credentials(string $email = self::TEACHER, string $password = 'password123'): array
    {
        return compact('email', 'password');
    }

    private function token(string $email = self::TEACHER, string $password = 'password123'): string
    {
        return $this->postJson('/api/v1/auth/login', $this->credentials($email, $password))->assertOk()->json('token');
    }

    private function employee(int $branch = 1, bool $link = true): int
    {
        $employee = DB::table('employees')->insertGetId(['branch_id' => $branch, 'employee_code' => "T-CHECK-$branch", 'full_name' => 'معلم تجريبي', 'job_title' => 'معلم',
            'role_code' => 'teacher', 'contract_type' => 'full_time', 'basic_salary' => 100, 'hire_date' => '2026-01-01', 'status' => 'active', 'email' => self::TEACHER]);
        if ($link) {
            DB::table('users')->where('email', self::TEACHER)->update(['employee_id' => $employee]);
        }

        return $employee;
    }

    private function frame(int $branch = 1, string $label = '2026-2027', string $state = 'active'): array
    {
        DB::table('academic_years')->insertOrIgnore(['name' => $label]);
        $year = DB::table('academic_years')->where('name', $label)->value('id');
        $branchYear = DB::table('academic_branch_years')->insertGetId(['year_id' => $year, 'branch_id' => $branch, 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-01', 'state' => $state]);
        if ($state === 'active') {
            DB::table('academic_active_years')->insert(['branch_id' => $branch, 'branch_year_id' => $branchYear]);
        }
        $grade = DB::table('grade_levels')->insertGetId(['branch_id' => $branch, 'name' => "صف تجريبي $branch $label", 'stage' => 'عام', 'is_active' => true]);

        return [$year, $branchYear, $grade];
    }

    private function section(array $frame, string $name, bool $archived = false): int
    {
        return DB::table('academic_sections')->insertGetId(['branch_year_id' => $frame[1], 'grade_id' => $frame[2], 'name' => $name, 'archived' => $archived]);
    }

    private function subject(array $frame, string $name): int
    {
        $subject = DB::table('academic_subjects')->insertGetId(['name' => $name]);

        return DB::table('academic_grade_subjects')->insertGetId(['branch_year_id' => $frame[1], 'grade_id' => $frame[2], 'subject_id' => $subject]);
    }

    private function assign(int $employee, int $section, int $subject, string $from = '2026-12-01', string $to = '2027-05-01'): int
    {
        return DB::table('academic_teaching_assignments')->insertGetId(['employee_id' => $employee, 'section_id' => $section, 'grade_subject_id' => $subject, 'starts_on' => $from, 'ends_before' => $to]);
    }

    private function student(string $name, int $section, int $year, string $state = 'current', ?string $ends = null, bool $current = true): int
    {
        $student = (array) DB::table('students')->first();
        unset($student['id']);
        $studentId = DB::table('students')->insertGetId(array_replace($student, ['full_name' => $name, 'academic_code' => $name, 'status' => 'active']));
        $enrollment = DB::table('academic_enrollments')->insertGetId(['student_id' => $studentId, 'year_id' => $year]);
        $placement = DB::table('academic_placements')->insertGetId(['enrollment_id' => $enrollment, 'section_id' => $section, 'starts_on' => '2026-12-01', 'ends_before' => $ends, 'state' => $state]);
        if ($current) {
            DB::table('academic_current_placements')->insert(['student_id' => $studentId, 'placement_id' => $placement]);
        }

        return $studentId;
    }

    private function apiRoster(int $section, int $subject): string
    {
        return "/api/v1/teacher/sections/$section/subjects/$subject/students";
    }

    private function webRoster(int $section, int $subject): string
    {
        return "/admin/teacher/sections/$section/subjects/$subject";
    }

    public function test_email_collision_does_not_link_and_no_school_data_is_returned(): void
    {
        $employee = $this->employee(link: false);
        $frame = $this->frame();
        $section = $this->section($frame, 'فصل خاص');
        $subject = $this->subject($frame, 'مادة خاصة');
        $this->assign($employee, $section, $subject);
        $login = $this->postJson('/api/v1/auth/login', $this->credentials())->assertOk()->assertJsonMissingPath('institution')->assertJsonMissingPath('user.branch_name');
        $this->withToken($login->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonMissingPath('institution');
        $this->getJson(self::HOME)->assertExactJson(['overview' => ['section_count' => 0, 'subject_assignment_count' => 0], 'sections' => [], 'attendance_duties' => [], 'tools' => ['roster' => false, 'bank' => false, 'homework' => false, 'exams' => false, 'schedule' => false, 'results' => false, 'learning' => false]]);
        $this->getJson($this->apiRoster($section, $subject))->assertNotFound();
        $this->post('/admin/login', $this->credentials())->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('لسه ما اتسند ليك أي فصل أو مادة')->assertDontSee('فصل خاص')->assertDontSee('مادة خاصة');
    }

    public function test_exact_pair_is_enforced_on_web_and_api_and_roster_uses_current_enrollment(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $b = $this->section($frame, 'ب');
        $math = $this->subject($frame, 'الرياضيات');
        $history = $this->subject($frame, 'التاريخ');
        $this->assign($employee, $a, $math);
        $this->assign($employee, $b, $history);
        $this->student('طالب مسند', $a, $frame[0]);
        $this->student('طالب الفصل الآخر', $b, $frame[0]);
        $this->student('طالب انتهى قيده', $a, $frame[0], ends: self::TODAY);
        $this->student('طالب مستقبلي', $a, $frame[0], state: 'planned', current: false);
        $this->student('طالب من غير قيد حالي', $a, $frame[0], current: false);

        $this->withToken($this->token())->getJson(self::HOME)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('overview', ['section_count' => 2, 'subject_assignment_count' => 2])
            ->assertJsonPath('sections.0.subjects', [['id' => $math, 'name' => 'الرياضيات']])
            ->assertJsonPath('sections.1.subjects', [['id' => $history, 'name' => 'التاريخ']]);
        $this->getJson($this->apiRoster($a, $math))->assertOk()->assertJsonCount(1, 'students.data')
            ->assertJsonPath('students.data.0', ['full_name' => 'طالب مسند', 'academic_code' => 'طالب مسند']);
        $this->getJson($this->apiRoster($a, $history))->assertNotFound();
        $this->getJson($this->apiRoster($b, $math))->assertNotFound();
        $this->post('/admin/login', $this->credentials())->assertRedirect('/admin');
        $this->get('/admin')->assertSee('فصولي وموادي')->assertSee('الرياضيات')->assertSee('التاريخ')->assertDontSee('طالب مسند');
        $this->get($this->webRoster($a, $math))->assertOk()->assertSee('طالب مسند')->assertDontSee('طالب الفصل الآخر')->assertDontSee('طالب انتهى قيده')->assertDontSee('طالب من غير قيد حالي');
        $this->get($this->webRoster($a, $history))->assertNotFound();
    }

    public function test_only_current_dates_active_years_unarchived_sections_and_authorized_branches(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $math = $this->subject($frame, 'الرياضيات');
        $a = $this->section($frame, 'الحالي');
        $activeAssignment = $this->assign($employee, $a, $math, from: self::TODAY);
        $this->assign($employee, $this->section($frame, 'منتهي'), $math, to: self::TODAY);
        $this->assign($employee, $this->section($frame, 'مستقبلي'), $math, from: '2026-12-22');
        $this->assign($employee, $this->section($frame, 'مؤرشف', true), $math);
        $draft = $this->frame(label: '2027-2028', state: 'draft');
        $this->assign($employee, $this->section($draft, 'مسودة'), $this->subject($draft, 'رسم'));
        $other = $this->frame(branch: 2);
        $cross = $this->section($other, 'فرع آخر');
        $crossSubject = $this->subject($other, 'فيزياء');
        $this->assign($employee, $cross, $crossSubject);
        $this->withToken($this->token())->getJson(self::HOME)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.name', 'الحالي');
        $this->getJson($this->apiRoster($cross, $crossSubject))->assertNotFound();
        DB::table('academic_teacher_branches')->insert(['employee_id' => $employee, 'branch_id' => 2]);
        $this->getJson(self::HOME)->assertJsonCount(2, 'sections');
        $this->getJson($this->apiRoster($cross, $crossSubject))->assertOk();
        DB::table('academic_teacher_branches')->where('employee_id', $employee)->delete();
        DB::table('academic_teaching_assignments')->where('id', $activeAssignment)->update(['ends_before' => self::TODAY]);
        $this->getJson(self::HOME)->assertJsonCount(0, 'sections');
        $this->getJson($this->apiRoster($a, $math))->assertNotFound();
    }

    public function test_permissions_remain_required_and_legacy_reads_writes_exports_are_disabled_even_with_assignment(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $math = $this->subject($frame, 'رياضيات');
        $this->assign($employee, $a, $math);
        $this->withToken($this->token());
        foreach (['students', 'academic-catalog', 'timetables', 'attendances', 'exams', 'courses', 'reports/export', 'students/1/certificate'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertForbidden();
        }
        foreach (['timetables', 'attendances', 'exams', 'ai/generate', 'courses/1/assignments'] as $path) {
            $this->postJson('/api/v1/'.$path, ['section_id' => $a, 'subject_id' => $math])->assertForbidden();
        }
        $this->post('/admin/login', $this->credentials())->assertRedirect('/admin');
        $this->get('/admin/academic-enrollment')->assertForbidden();
        $this->get('/admin/branches')->assertForbidden();
        $this->get('/admin/courses')->assertForbidden();
        $this->get('/admin/reports/financial-ledger?export=xlsx')->assertForbidden();
        $this->post('/admin/academic-enrollment/assign')->assertForbidden();
        DB::table('erp_roles')->where('code', 'teacher')->update(['permissions' => json_encode(['courses.manage'])]);
        PermissionCatalog::clearCache();
        $this->getJson(self::HOME)->assertJsonPath('sections.0.id', $a)->assertJsonPath('tools.roster', false);
        $this->getJson($this->apiRoster($a, $math))->assertForbidden();
        $this->get($this->webRoster($a, $math))->assertForbidden();
        $this->get('/admin')->assertOk()->assertDontSee('كشف الطلاب');
    }

    public function test_staff_provisioning_does_not_create_portal_accounts(): void
    {
        $this->withToken($this->token('admin@madar.edu'))->postJson('/api/v1/employees', [
            'branch_id' => 1, 'full_name' => 'موظف تجريبي', 'email' => 'not-portal@example.test', 'job_title' => 'معلم', 'role' => 'guardian',
            'contract_type' => 'full_time', 'basic_salary' => 100, 'currency_code' => 'SDG', 'hire_date' => self::TODAY, 'create_login' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'not-portal@example.test']);
    }

    private function invite(string $email, string $role = 'teacher'): array
    {
        return $this->withToken($this->token('admin@madar.edu'))->postJson('/api/v1/employees', [
            'branch_id' => 1, 'full_name' => 'موظف تجريبي', 'email' => $email, 'job_title' => 'معلم', 'role' => $role,
            'contract_type' => 'full_time', 'basic_salary' => 100, 'currency_code' => 'SDG', 'hire_date' => self::TODAY, 'create_login' => true,
            'password' => 'UnsafeSharedOldValue',
        ])->assertCreated()->assertJsonMissingPath('initial_password')->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    private function passwordChange(string $code): array
    {
        return ['current_password' => $code, 'new_password' => self::PERSONAL, 'new_password_confirmation' => self::PERSONAL];
    }

    public function test_web_requires_reset_and_redeeming_invitation_invalidates_other_clients(): void
    {
        $email = 'invite-web@example.test';
        $invite = $this->invite($email);
        $other = $this->invite('invite-second@example.test');
        $code = $invite['invitation_code'];
        $this->assertNotSame($code, $other['invitation_code']);
        $this->assertGreaterThanOrEqual(32, strlen($code));
        $this->assertDatabaseHas('users', ['email' => $email, 'employee_id' => $invite['id'], 'must_change_password' => true]);
        $this->assertTrue(Hash::check($code, DB::table('users')->where('email', $email)->value('password')));
        $this->assertStringNotContainsString($code, DB::table('audit_logs')->pluck('payload')->implode(' '));
        $this->withToken($this->token($email, $code))->getJson(self::HOME)->assertForbidden();
        $this->getJson('/api/v1/auth/me')->assertJsonMissingPath('institution')->assertJsonPath('user.permissions', []);
        $this->post('/admin/login', $this->credentials($email, $code))->assertRedirect('/admin/password');
        $this->get('/admin')->assertRedirect('/admin/password');
        $this->get('/admin/courses')->assertRedirect('/admin/password');
        $this->get('/admin/password')->assertSee('رمز الدعوة');
        $this->post('/admin/password', $this->passwordChange($code))->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('لسه ما اتسند ليك أي فصل أو مادة');
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $this->credentials($email, $code))->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $this->credentials($email, self::PERSONAL))->assertOk()->assertJsonPath('user.must_change_password', false);
    }

    public function test_expired_invitation_holds_existing_sessions_and_can_be_reissued_for_exact_account(): void
    {
        $email = 'invite-expired@example.test';
        $invite = $this->invite($email, 'vice_principal');
        $code = $invite['invitation_code'];
        $this->withToken($this->token($email, $code))->getJson('/api/v1/students')->assertForbidden();
        $this->post('/admin/login', $this->credentials($email, $code))->assertRedirect('/admin/password');
        $this->travel(73)->hours();
        $this->get('/admin/password')->assertRedirect('/admin/login');
        $this->postJson('/api/v1/auth/change-password', $this->passwordChange($code))->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $this->credentials($email, $code))->assertUnauthorized();
        $id = DB::table('users')->where('email', $email)->value('id');
        $this->artisan('staff:reissue-invite', ['user_id' => $id])->expectsConfirmation('Replace this pending invitation and revoke all its existing sessions?', 'yes')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $id, 'auth_version' => 2, 'must_change_password' => true]);
        $this->postJson('/api/v1/auth/login', $this->credentials($email, $code))->assertUnauthorized();
    }

    public function test_existing_teacher_requires_explicit_verified_link(): void
    {
        $employee = $this->employee(link: false);
        $wrongBranch = $this->employee(branch: 2, link: false);
        $id = DB::table('users')->where('email', self::TEACHER)->value('id');
        $this->artisan('staff:link-teacher', ['user_id' => $id, 'employee_id' => $wrongBranch])->assertFailed();
        $this->artisan('staff:link-teacher', ['user_id' => $id, 'employee_id' => $employee])
            ->expectsConfirmation('Have you verified both records are the same person? Link now?', 'yes')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $id, 'employee_id' => $employee]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff_teacher_linked', 'entity_id' => $employee]);
    }

    private function toolsUrl(int $section, int $subject, string $path, bool $web = false): string
    {
        return ($web ? '/admin' : '/api/v1')."/teacher/sections/$section/subjects/$subject/tools/$path";
    }

    public function test_teacher_tools_share_exact_pair_checks_for_read_create_and_cross_exam_identifiers(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $b = $this->section($frame, 'ب');
        $math = $this->subject($frame, 'الرياضيات');
        $physics = $this->subject($frame, 'الفيزياء');
        $this->assign($employee, $a, $math);
        $this->assign($employee, $b, $physics);
        $this->withToken($this->token());
        $this->getJson(self::HOME)->assertJsonPath('tools.bank', true)->assertJsonPath('tools.homework', true)->assertJsonPath('tools.exams', true);
        $bankData = ['body' => 'اشرح فكرة النهايات.', 'question_type' => 'essay', 'difficulty' => 'medium', 'answer_key' => 'إجابة تجريبية'];
        $hwData = ['title' => 'تمرين النهايات', 'body' => 'حل السؤال الأول.', 'scheduled_on' => '2027-01-05', 'max_score' => 20];
        $examData = ['title' => 'امتحان تجريبي', 'scheduled_on' => '2027-01-05', 'max_score' => 10, 'duration_minutes' => 45];
        foreach (['bank'=>$bankData, 'homework'=>$hwData, 'exams'=>$examData] as $kind => $data) {
            $this->getJson($this->toolsUrl($a, $physics, $kind))->assertNotFound();
            $this->postJson($this->toolsUrl($a, $physics, $kind), $data)->assertNotFound();
            $this->getJson($this->toolsUrl($b, $math, $kind))->assertNotFound();
        }
        $bank = $this->postJson($this->toolsUrl($a, $math, 'bank'), $bankData + ['section_id' => $b, 'grade_subject_id' => $physics])->assertCreated()->json('id');
        $this->assertDatabaseHas('academic_teacher_items', ['id' => $bank, 'section_id' => $a, 'grade_subject_id' => $math]);
        $otherBank = $this->postJson($this->toolsUrl($b, $physics, 'bank'), array_replace($bankData, ['body' => 'ما قانون أوم؟']))->assertCreated()->json('id');
        $this->postJson($this->toolsUrl($a, $math, 'homework'), $hwData)->assertCreated();
        $exam = $this->postJson($this->toolsUrl($a, $math, 'exams'), $examData)->assertCreated()->json('id');
        $this->getJson($this->toolsUrl($a, $math, "exams/$exam"))->assertOk()->assertJsonCount(1, 'bank')->assertJsonPath('bank.0.id', $bank);
        $this->getJson($this->toolsUrl($b, $physics, "exams/$exam"))->assertNotFound();
        $this->postJson($this->toolsUrl($b, $physics, "exams/$exam/questions"), ['bank_id' => $otherBank, 'marks'=>2])->assertNotFound();
        $this->postJson($this->toolsUrl($a, $math, "exams/$exam/questions"), ['bank_id' => $otherBank, 'marks'=>2])->assertNotFound();
        $this->postJson($this->toolsUrl($a, $math, "exams/$exam/questions"), ['bank_id' => $bank, 'marks'=>9])->assertCreated();
        $this->postJson($this->toolsUrl($a, $math, "exams/$exam/questions"), ['body'=>'اذكر مثالاً آخر.', 'question_type'=>'short_answer', 'marks'=>2])->assertUnprocessable()->assertJsonValidationErrors('marks');
        $this->getJson($this->toolsUrl($a, $math, "exams/$exam"))->assertJsonPath('questions.data.0.answer_key', $bankData['answer_key']);
        $this->assertStringNotContainsString($bankData['answer_key'], DB::table('audit_logs')->pluck('payload')->implode(' '));
    }

    public function test_teacher_tools_web_is_real_and_fails_closed_after_revocation(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $math = $this->subject($frame, 'الرياضيات');
        $assign = $this->assign($employee, $a, $math);
        $this->get($this->toolsUrl($a, $math, 'homework', true))->assertRedirect('/admin/login');
        $this->post('/admin/login', $this->credentials())->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('بنك الأسئلة')->assertSee('الواجبات')->assertSee('الامتحانات');
        $this->get($this->toolsUrl($a, $math, 'homework', true))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('ما بتظهر للطلاب');
        $this->post($this->toolsUrl($a, $math, 'bank', true), ['body'=>'نص سؤال ويب تجريبي.', 'question_type'=>'essay', 'difficulty'=>'easy'])->assertRedirect();
        $this->get($this->toolsUrl($a, $math, 'bank', true))->assertOk()->assertSee('نص سؤال ويب تجريبي.');
        $this->postJson($this->toolsUrl($a, $math, 'homework', true), ['title'=>'موعد غير صالح', 'scheduled_on'=>'2028-01-05','max_score'=>20])->assertUnprocessable()->assertJsonValidationErrors('scheduled_on');
        $url = $this->toolsUrl($a, $math, 'exams', true);
        $this->post($url, ['title'=>'مسودة امتحان من الويب', 'max_score'=>10, 'duration_minutes'=>45])->assertRedirect($url.'/2');
        $this->get($url.'/2')->assertOk()->assertSee('مسودة امتحان من الويب')->assertSee('إضافة من بنك أسئلة المادة والفصل');
        DB::table('academic_teaching_assignments')->where('id', $assign)->update(['ends_before' => self::TODAY]);
        $this->get('/admin')->assertOk()->assertDontSee('بنك الأسئلة');
        $this->get($url.'/2')->assertNotFound();
        $this->postJson($url.'/2/questions', ['body'=>'سؤال بعد نهاية الإسناد', 'marks'=>2, 'question_type'=>'essay'])->assertNotFound();
        $this->withToken($this->token())->postJson($this->toolsUrl($a, $math, 'bank'), ['body'=>'لازم ما يتحفظ', 'difficulty'=>'easy', 'question_type'=>'essay'])->assertNotFound();
    }

    public function test_teacher_tools_require_module_permission_or_addon_and_drafts_do_not_leak_to_legacy_apis(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $math = $this->subject($frame, 'الرياضيات');
        $this->assign($employee, $a, $math);
        $teacher = $this->token();
        $this->withToken($teacher)->postJson($this->toolsUrl($a, $math, 'homework'), ['title'=>'مسودة مخصصة للفصل', 'scheduled_on'=>'2027-01-20', 'max_score'=>20])->assertCreated();
        $this->postJson($this->toolsUrl($a, $math, 'exams'), ['title'=>'امتحان خاص بالمعلم', 'max_score'=>100, 'duration_minutes'=>90])->assertCreated();
        DB::table('erp_roles')->where('code', 'teacher')->update(['permissions' => json_encode(['questions.manage', 'exams.manage'])]);
        DB::table('institution_settings')->update(['addon_features' => json_encode(['question_bank' => false])]);
        PermissionCatalog::clearCache();
        $this->getJson(self::HOME)->assertJsonPath('tools.homework', false)->assertJsonPath('tools.bank', false)->assertJsonPath('tools.exams', true);
        $this->getJson($this->toolsUrl($a, $math, 'bank'))->assertForbidden();
        $this->postJson($this->toolsUrl($a, $math, 'homework'), ['title'=>'لا يسمح بالحفظ'])->assertForbidden();
        $this->withToken($this->token('student@madar.edu'))->getJson($this->toolsUrl($a, $math, 'exams'))->assertForbidden();
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertDontSee('مسودة مخصصة للفصل')->assertDontSee('امتحان خاص بالمعلم');
        $this->withToken($this->token('admin@madar.edu'))->getJson('/api/v1/exams')->assertOk()->assertDontSee('امتحان خاص بالمعلم');
    }

}
