<?php

namespace Tests\Feature;

use App\Services\Academics\Enrollment;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademicEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/academic-enrollment';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(InitialErpSeeder::class);
        DB::table('institution_settings')->update(['setup_completed' => true]);
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 9, 10)->setTime(12, 0));
    }

    private function asWeb(string $user = 'admin'): void
    {
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', "$user@madar.edu")->value('id')]);
    }

    private function asApi(string $user = 'admin'): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => "$user@madar.edu", 'password' => 'password123'])->assertOk()->json('token'));
    }

    private function year(int $branch, string $year, string $start, string $end): int
    {
        $this->post(self::URL.'/year', ['branch_id' => $branch, 'tab' => 'setup', 'name' => $year, 'starts_on' => $start, 'ends_on' => $end])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('academic_branch_years as y')->join('academic_years as g', 'g.id', '=', 'y.year_id')->where(['y.branch_id' => $branch, 'g.name' => $year])->value('y.id');
    }

    private function grade(int $branch, string $name): int
    {
        return DB::table('grade_levels')->insertGetId(['branch_id' => $branch, 'name' => $name, 'stage' => 'تجريبي', 'sort_order' => 1, 'is_active' => true]);
    }

    private function section(int $branch, int $year, int $grade, string $name): int
    {
        $this->post(self::URL.'/section', ['branch_id' => $branch, 'year' => $year, 'tab' => 'setup', 'grade_id' => $grade, 'name' => $name])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('academic_sections')->where(['branch_year_id' => $year, 'grade_id' => $grade, 'name' => $name])->value('id');
    }

    private function activate(int $branch, int $year): void
    {
        $this->post(self::URL.'/activate', ['branch_id' => $branch, 'year' => $year, 'tab' => 'setup', 'confirm' => 1])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function teacher(int $branch, string $code): int
    {
        return DB::table('employees')->insertGetId(['branch_id' => $branch, 'employee_code' => $code, 'full_name' => "معلم تجريبي $code", 'job_title' => 'معلم', 'role_code' => 'teacher', 'contract_type' => 'full_time', 'basic_salary' => 250, 'hire_date' => '2024-01-01', 'status' => 'active']);
    }

    public function test_web_admin_can_add_a_branch_grade_before_a_year_and_use_it_for_a_section(): void
    {
        $this->asWeb();
        $scope = ['branch_id' => 1, 'tab' => 'setup'];
        $this->get(self::URL.'?branch_id=1')->assertOk()->assertSee('إضافة مرحلة للمؤسسة');
        $this->post(self::URL.'/stage', $scope + ['stage_name' => 'المرحلة المشتركة'])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(self::URL.'/stage', $scope + ['stage_name' => 'المرحلة المشتركة'])->assertUnprocessable()->assertJsonValidationErrors('stage_name');
        $stage = DB::table('academic_stages')->where('name', 'المرحلة المشتركة')->value('id');
        $other = 987654;
        $grade = ['grade_name' => 'الصف التجريبي', 'academic_stage_id' => $stage];
        $this->get(self::URL.'?branch_id=1')->assertOk()->assertSee('إضافة صف دراسي');
        $this->postJson(self::URL.'/grade', $scope + array_replace($grade, ['academic_stage_id' => $other]))->assertUnprocessable()->assertJsonValidationErrors('academic_stage_id');
        $this->post(self::URL.'/grade', $scope + $grade)->assertRedirect()->assertSessionHasNoErrors();
        $id = DB::table('grade_levels')->where(['branch_id' => 1, 'name' => $grade['grade_name']])->value('id');
        $this->assertDatabaseHas('grade_levels', ['id' => $id, 'stage' => 'المرحلة المشتركة', 'academic_stage_id' => $stage, 'is_active' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_grade', 'entity_type' => 'grade_level', 'entity_id' => $id]);
        $this->postJson(self::URL.'/grade', $scope + $grade)->assertUnprocessable()->assertJsonValidationErrors('grade_name');
        $year = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $this->get(self::URL.'?branch_id=1&year='.$year)->assertOk()->assertSee($grade['grade_name']);
        $this->assertNotNull($this->section(1, $year, $id, 'أ'));
        $this->get(self::URL.'?branch_id=1&year='.$year)->assertSee('الصف التجريبي · أ')->assertSee('المرحلة المشتركة');
        $this->asWeb('supervisor');
        $this->get(self::URL.'?branch_id=1')->assertOk()->assertDontSee('إضافة صف دراسي');
        $this->postJson(self::URL.'/grade', $scope + $grade)->assertForbidden();
        $this->postJson(self::URL.'/stage', $scope + ['stage_name' => 'تمهيدي'])->assertForbidden();
        $this->postJson(self::URL.'/grade', array_replace($scope, ['branch_id' => 2]) + $grade)->assertForbidden();
        $this->assertDatabaseMissing('grade_levels', ['branch_id' => 2, 'name' => $grade['grade_name']]);
    }

    public function test_staff_api_uses_shared_stages_with_branch_scoped_setup_on_both_surfaces(): void
    {
        $api = '/api/v1/academic-setup';
        $this->asApi();
        $base = ['tab' => 'setup', 'branch_id' => 1];
        $label = ['stage_name' => 'مرحلة مشتركة جديدة'];
        $this->postJson($api.'/stage', $base + $label)->assertOk();
        $stage = DB::table('academic_stages')->where('name', $label['stage_name'])->value('id');
        $this->getJson($api.'?branch_id=2')->assertOk()->assertJsonFragment(['id' => $stage, 'name' => $label['stage_name']]);
        $this->postJson($api.'/stage', ['tab' => 'setup', 'branch_id' => 2] + $label)->assertUnprocessable();
        $this->postJson($api.'/grade', $base + ['grade_name' => 'صف الفرع الأول', 'academic_stage_id' => $stage])->assertOk();
        $grade = DB::table('grade_levels')->where('name', 'صف الفرع الأول')->value('id');
        $year = $this->postJson($api.'/year', $base + ['name' => '2026-2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30'])->assertOk()->json('context.year');
        $this->getJson($api.'?branch_id=1&year='.$year)->assertOk()->assertJsonPath('reviewState.eligible', false);
        $scope = $base + ['year' => $year];
        $section = $this->postJson($api.'/section', $scope + ['grade_id' => $grade, 'name' => 'ب'])->assertOk()->json('context.section');
        $this->postJson($api.'/period', $scope + ['name' => 'الفترة الأولى', 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-31'])->assertOk();
        $teach = array_replace($scope, ['tab' => 'teaching', 'section' => $section]);
        $this->postJson($api.'/subject', $teach + ['name' => 'فيزياء'])->assertOk();
        $subject = DB::table('academic_grade_subjects')->value('id');
        $employee = $this->teacher(1, 'T-API');
        $this->postJson($api.'/assign', $teach + ['employee' => $employee, 'subject' => $subject, 'starts_on' => '2026-09-10', 'ends_before' => '2027-07-01'])->assertOk();
        $this->getJson($api.'?'.http_build_query($teach))->assertOk()->assertJsonPath('sections.0.academic_stage_id', $stage)
            ->assertJsonPath('assignments.data.0.subject', 'فيزياء')->assertJsonMissingPath('roster');
        $this->postJson($api.'/activate', $scope)->assertUnprocessable();
        $this->postJson($api.'/activate', $scope + ['confirm' => true])->assertOk();
        $this->asWeb();
        $this->get(self::URL.'?branch_id=1&year='.$year.'&step=sections&grade_id='.$grade)->assertOk()->assertSee('صف الفرع الأول · ب')->assertSee('مرحلة مشتركة جديدة');
        $this->get(self::URL.'?branch_id=2&step=stages')->assertOk()->assertSee('مرحلة مشتركة جديدة')->assertDontSee('صف الفرع الأول');
        $this->asApi('supervisor');
        $this->getJson($api.'?branch_id=2')->assertForbidden();
        $this->getJson($api.'?branch_id=1&tab=roster')->assertUnprocessable();
        $this->postJson($api.'/stage', $base + ['stage_name' => 'غير مصرح بها'])->assertForbidden();
        $this->postJson($api.'/activate', $scope + ['confirm' => true])->assertForbidden();
        $this->asApi('teacher');
        $this->getJson($api.'?branch_id=1')->assertForbidden();
    }

    public function test_same_day_assignment_appears_on_existing_teacher_session_only_for_linked_employee(): void
    {
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 12, 22)->setTime(8, 0));
        $this->asWeb();
        $year = $this->year(1, '2026-2027', '2026-12-01', '2027-11-30');
        $section = $this->section(1, $year, $this->grade(1, 'الصف التجريبي'), 'أ');
        $this->activate(1, $year);
        $employee = $this->teacher(1, 'TEACHER-TEST');
        $scope = ['branch_id' => 1, 'year' => $year, 'section' => $section, 'tab' => 'teaching'];
        $this->post(self::URL.'/subject', $scope + ['name' => 'فيزياء تجريبية'])->assertSessionHasNoErrors();
        $subject = DB::table('academic_grade_subjects')->value('id');
        $this->asApi('teacher');
        $url = '/api/v1/teacher/workspace';
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'sections');
        $this->post(self::URL.'/assign', $scope + ['subject' => $subject, 'employee' => $employee,
            'starts_on' => '2026-12-22', 'ends_before' => '2027-12-01'])->assertSessionHasNoErrors();
        $page = self::URL.'?'.http_build_query($scope);
        $this->get($page)->assertSee('ما في حساب معلم مرتبط بملف الموظف ده.');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'sections');
        $user = DB::table('users')->where('email', 'teacher@madar.edu')->value('id');
        $this->artisan('staff:link-teacher', ['user_id' => $user, 'employee_id' => $employee])
            ->expectsConfirmation('Have you verified both records are the same person? Link now?', 'yes')->assertSuccessful();
        $this->getJson($url)->assertOk()->assertJsonPath('sections.0.id', $section)
            ->assertJsonPath('sections.0.subjects.0.name', 'فيزياء تجريبية');
        $this->get($page)->assertDontSee('ما في حساب معلم مرتبط بملف الموظف ده.');
    }

    public function test_distinct_branch_dates_and_periods_share_one_name_and_activate_independently(): void
    {
        $this->asWeb();
        $y1 = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $y2 = $this->year(2, '2026-2027', '2026-09-15', '2027-07-30');
        $this->assertDatabaseCount('academic_years', 1);
        $g1 = $this->grade(1, 'الثالث الابتدائي');
        $g2 = $this->grade(2, 'التمهيدي');
        $this->section(1, $y1, $g1, 'أ');
        $this->section(2, $y2, $g2, 'ب');
        $path = self::URL.'?branch_id=1&year='.$y1;
        $this->post(self::URL.'/period', ['branch_id' => 1, 'year' => $y1, 'tab' => 'setup', 'name' => 'الفترة الأولى', 'starts_on' => '2026-09-02', 'ends_on' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->postJson(self::URL.'/period', ['branch_id' => 1, 'year' => $y1, 'tab' => 'setup', 'name' => 'الفترة المتداخلة', 'starts_on' => '2026-12-31', 'ends_on' => '2027-01-08'])->assertUnprocessable();
        $this->get($path)->assertOk()->assertSee('الفترة الأولى')->assertSee('الثالث الابتدائي')->assertDontSee('التمهيدي')->assertDontSee('الشعبة');
        $this->activate(1, $y1);
        $this->postJson(self::URL.'/activate', ['branch_id' => 2, 'year' => $y2, 'tab' => 'setup', 'confirm' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('academic_active_years', 1);
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 9, 15)->setTime(0, 1));
        $this->activate(2, $y2);
        $this->assertDatabaseHas('academic_active_years', ['branch_id' => 1, 'branch_year_id' => $y1]);
        $this->assertDatabaseHas('academic_active_years', ['branch_id' => 2, 'branch_year_id' => $y2]);
        $this->assertDatabaseHas('academic_branch_years', ['id' => $y2, 'starts_on' => '2026-09-15', 'ends_on' => '2027-07-30']);
    }

    public function test_review_move_preview_and_activation_keep_student_and_accounting_history(): void
    {
        $this->asWeb();
        $g1 = $this->grade(1, 'الثالث الثانوي');
        $g2 = $this->grade(2, 'الأول الثانوي');
        $year = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $future = $this->year(2, '2027-2028', '2027-07-20', '2028-06-30');
        $a = $this->section(1, $year, $g1, 'أ');
        $b = $this->section(1, $year, $g1, 'ب');
        $c = $this->section(2, $future, $g2, 'ج');
        $this->activate(1, $year);
        $student = DB::table('students')->where('academic_code', 'STU-26-1001')->first();
        DB::table('invoices')->insert(['branch_id' => 1, 'student_id' => $student->id, 'academic_year' => '2026-2027', 'invoice_number' => 'INV-ACADEMIC-STABLE', 'gross_amount' => 100, 'discount_amount' => 0, 'net_amount' => 100, 'paid_amount' => 0, 'currency_code' => 'SDG', 'status' => 'unpaid']);
        $billing = DB::table('invoices')->where('invoice_number', 'INV-ACADEMIC-STABLE')->first();
        $financial = DB::table('financial_settings')->get()->all();
        $parentLinks = DB::table('student_guardian_links')->get()->all();
        $scope = ['branch_id' => 1, 'year' => $year, 'section' => $a, 'tab' => 'roster'];
        $this->assertDatabaseCount('academic_enrollments', 0);
        $this->get(self::URL.'?'.http_build_query($scope))->assertOk()->assertSee('طلاب يحتاجوا مراجعة')->assertSee($student->full_name);
        $this->post(self::URL.'/place', $scope + ['student' => $student->id, 'starts_on' => '2026-09-03'])->assertSessionHasNoErrors();
        $this->postJson(self::URL.'/place', $scope + ['student' => $student->id, 'starts_on' => '2026-09-04'])->assertUnprocessable();
        $this->postJson(self::URL.'/archive', $scope)->assertUnprocessable();
        $this->asApi();
        $this->getJson('/api/v1/students/'.$student->id.'/transfer-destinations')->assertOk()
            ->assertJsonPath('requires_enrollment', true)->assertJsonCount(0, 'destinations');
        $this->postJson('/api/v1/students/'.$student->id.'/transfer', ['target_branch_id' => 2])->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->post(self::URL.'/move', $scope + ['student' => $student->id, 'destination' => $b, 'starts_on' => '2026-09-10'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academic_placements', ['section_id' => $a, 'state' => 'ended', 'ends_before' => '2026-09-10']);
        $scope['section'] = $b;
        $this->postJson(self::URL.'/plan', $scope)->assertUnprocessable();
        $this->post(self::URL.'/preview', $scope + ['students' => [$student->id], 'destination' => $c, 'mode' => 'advance'])->assertSessionHas('academic_preview');
        $this->get(self::URL.'?'.http_build_query($scope))->assertOk()->assertSee('راجع الترفيع قبل الحفظ')->assertSee('2027-07-20');
        $this->postJson(self::URL.'/plan', $scope + ['preview_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->post(self::URL.'/plan', $scope + ['preview_key' => session('academic_preview.key')])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academic_placements', ['section_id' => $c, 'state' => 'planned', 'starts_on' => '2027-07-20']);
        $this->assertDatabaseHas('students', ['id' => $student->id, 'academic_code' => $student->academic_code, 'branch_id' => 1, 'grade_level' => 'الثالث الثانوي']);
        $this->travelTo(now('Africa/Khartoum')->setDate(2027, 7, 20)->setTime(9, 0));
        $this->activate(2, $future);
        $this->assertDatabaseHas('academic_placements', ['section_id' => $b, 'state' => 'ended', 'ends_before' => '2027-07-01']);
        $this->assertDatabaseHas('academic_placements', ['section_id' => $c, 'state' => 'current']);
        $this->assertDatabaseHas('students', ['id' => $student->id, 'academic_code' => $student->academic_code, 'branch_id' => 2, 'grade_level' => 'الأول الثانوي']);
        $this->assertDatabaseCount('academic_current_placements', 1);
        $this->assertEquals($billing, DB::table('invoices')->where('invoice_number', 'INV-ACADEMIC-STABLE')->first());
        $this->assertEquals($financial, DB::table('financial_settings')->get()->all());
        $this->assertEquals($parentLinks, DB::table('student_guardian_links')->get()->all());
    }

    public function test_transfer_destinations_respect_source_scope_and_exclude_inactive_branches(): void
    {
        $id = DB::table('students')->where('branch_id', 1)->value('id');
        $preview = "/api/v1/students/$id/transfer-destinations";
        $transfer = "/api/v1/students/$id/transfer";
        DB::table('branches')->where('id', 3)->update(['is_active' => false]);
        $this->asApi('teacher');
        $this->getJson($preview)->assertForbidden();
        $this->asApi('khartoum');
        $this->getJson($preview)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('source.id', 1)->assertJsonPath('requires_enrollment', false)
            ->assertJsonMissing(['id' => 3])->assertJsonCount(2, 'destinations');
        $this->assertDatabaseHas('students', ['id' => $id, 'branch_id' => 1]);
        $this->postJson($transfer, ['target_branch_id' => 3, 'expected_source_branch_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->postJson($transfer, ['target_branch_id' => 2, 'expected_source_branch_id' => 4])->assertConflict();
        $this->postJson($transfer, ['target_branch_id' => 2, 'expected_source_branch_id' => 1])->assertOk()
            ->assertJsonPath('from_branch_id', 1)->assertJsonPath('to_branch_id', 2);
        $this->getJson($preview)->assertForbidden();
        $this->assertDatabaseHas('students', ['id' => $id, 'branch_id' => 2]);
        $this->assertDatabaseHas('users', ['student_id' => $id, 'branch_id' => 2]);
    }

    public function test_branch_rollover_closes_prior_placements_without_auto_renewal(): void
    {
        $this->asWeb();
        $grade = $this->grade(1, 'الثالث الثانوي');
        $a = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $otherBranch = $this->year(2, '2026-2027', '2026-09-01', '2027-07-28');
        $b = $this->year(1, '2027-2028', '2027-07-12', '2028-06-15');
        $s1 = $this->section(1, $a, $grade, 'أ');
        $this->section(2, $otherBranch, $this->grade(2, 'التمهيدي'), 'أ');
        $this->section(1, $b, $grade, 'أ');
        $this->activate(1, $a);
        $this->activate(2, $otherBranch);
        $id = DB::table('students')->where('academic_code', 'STU-26-1001')->value('id');
        $this->post(self::URL.'/place', ['branch_id' => 1, 'year' => $a, 'section' => $s1, 'tab' => 'roster', 'student' => $id, 'starts_on' => '2026-09-10'])->assertSessionHasNoErrors();
        $this->travelTo(now('Africa/Khartoum')->setDate(2027, 7, 12)->startOfDay());
        $this->activate(1, $b);
        $this->assertDatabaseHas('academic_branch_years', ['id' => $a, 'state' => 'closed']);
        $this->assertDatabaseHas('academic_active_years', ['branch_id' => 2, 'branch_year_id' => $otherBranch]);
        $this->assertDatabaseHas('academic_placements', ['section_id' => $s1, 'state' => 'ended', 'ends_before' => '2027-07-01']);
        $this->assertDatabaseMissing('academic_current_placements', ['student_id' => $id]);
        $this->assertDatabaseCount('academic_enrollments', 1);
        $this->assertDatabaseHas('students', ['id' => $id, 'branch_id' => 1, 'grade_level' => 'الثالث الثانوي']);
    }

    public function test_section_registration_is_atomic_scoped_and_optional_for_older_staff(): void
    {
        $this->asWeb();
        $y1 = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $y2 = $this->year(2, '2026-2027', '2026-09-06', '2027-06-20');
        $a = $this->section(1, $y1, $this->grade(1, 'الثالث المتوسط'), 'أ');
        $b = $this->section(2, $y2, $this->grade(2, 'الثالث المتوسط'), 'ب');
        $this->activate(1, $y1);
        $this->activate(2, $y2);
        $this->asApi();
        $payload = ['branch_id' => 1, 'academic_section_id' => $a, 'grade_level' => 'الثالث المتوسط', 'full_name' => 'اسم طالب تجريبي', 'request_key' => (string) Str::uuid(),
            'parents' => ['father' => ['mode' => 'new', 'name' => 'أحمد ولي تجريبي'], 'mother' => ['mode' => 'unavailable', 'reason_choice' => 'deceased']]];
        $before = DB::table('students')->count();
        $this->postJson('/api/v1/students', array_replace($payload, ['academic_section_id' => $b]))->assertNotFound();
        $this->assertDatabaseCount('students', $before);
        $one = $this->postJson('/api/v1/students', $payload)->assertCreated()->json('student_id');
        $this->postJson('/api/v1/students', $payload)->assertOk()->assertJsonPath('student_id', $one);
        $this->assertDatabaseCount('academic_current_placements', 1);
        unset($payload['academic_section_id']);
        $two = $this->postJson('/api/v1/students', array_replace($payload, ['request_key' => (string) Str::uuid(), 'full_name' => 'اسم طالب قديم']))->assertCreated()->json('student_id');
        $this->assertDatabaseMissing('academic_current_placements', ['student_id' => $two]);
        $this->assertTrue(app(Enrollment::class)->pendingReview(1)->where('st.id', $two)->exists());
    }

    public function test_multiple_teachers_and_cross_branch_without_extra_access_or_hr_edits(): void
    {
        $this->asWeb();
        $year = $this->year(1, '2026-2027', '2026-09-01', '2027-06-30');
        $grade = $this->grade(1, 'الثالث المتوسط');
        $a = $this->section(1, $year, $grade, 'أ');
        $b = $this->section(1, $year, $grade, 'ب');
        $teacherA = $this->teacher(1, 'T-A');
        $teacherB = $this->teacher(2, 'T-B');
        $teacherBefore = DB::table('employees')->where('id', $teacherB)->first();
        $s = ['branch_id' => 1, 'year' => $year, 'section' => $a, 'tab' => 'teaching'];
        $this->post(self::URL.'/subject', $s + ['name' => 'الرياضيات'])->assertSessionHasNoErrors();
        $math = DB::table('academic_grade_subjects')->value('id');
        $dates = ['subject' => $math, 'starts_on' => '2026-09-10', 'ends_before' => '2027-07-01'];
        $this->postJson(self::URL.'/assign', $s + $dates + ['employee' => $teacherB])->assertNotFound();
        $this->asWeb('supervisor');
        $this->postJson(self::URL.'/teacher-branch', $s + ['employee' => $teacherB])->assertForbidden();
        $this->asWeb();
        $this->post(self::URL.'/teacher-branch', $s + ['employee' => $teacherB])->assertSessionHasNoErrors();
        $this->post(self::URL.'/assign', $s + $dates + ['employee' => $teacherA])->assertSessionHasNoErrors();
        $this->post(self::URL.'/assign', $s + $dates + ['employee' => $teacherB])->assertSessionHasNoErrors();
        $this->postJson(self::URL.'/assign', $s + $dates + ['employee' => $teacherA])->assertUnprocessable();
        $this->post(self::URL.'/assign', array_replace($s, ['section' => $b]) + $dates + ['employee' => $teacherA])->assertSessionHasNoErrors();
        $first = DB::table('academic_teaching_assignments')->where(['employee_id' => $teacherA, 'section_id' => $a])->value('id');
        $this->post(self::URL.'/end-assignment', $s + ['assignment' => $first, 'ends_before' => '2026-09-21'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academic_teaching_assignments', ['id' => $first, 'ends_before' => '2026-09-21']);
        $this->assertDatabaseHas('academic_teaching_assignments', ['section_id' => $a, 'employee_id' => $teacherB, 'ends_before' => '2027-07-01']);
        $other = $this->year(2, '2026-2027', '2026-09-08', '2027-06-22');
        $second = $this->section(2, $other, $this->grade(2, 'الأول المتوسط'), 'أ');
        $otherScope = ['branch_id' => 2, 'year' => $other, 'section' => $second, 'tab' => 'teaching'];
        $this->post(self::URL.'/subject', $otherScope + ['name' => 'الرياضيات'])->assertSessionHasNoErrors();
        $otherMath = DB::table('academic_grade_subjects')->where('branch_year_id', $other)->value('id');
        $this->post(self::URL.'/assign', $otherScope + ['subject' => $otherMath, 'starts_on' => '2026-09-10', 'ends_before' => '2027-06-23', 'employee' => $teacherB])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academic_teaching_assignments', ['section_id' => $second, 'employee_id' => $teacherB]);
        $this->assertDatabaseCount('employees', 2);
        $this->assertEquals($teacherBefore, DB::table('employees')->where('id', $teacherB)->first());
        $path = self::URL.'?'.http_build_query($s);
        $this->asWeb('teacher');
        $this->get($path)->assertForbidden();
        $this->postJson(self::URL.'/assign', $s + $dates + ['employee' => $teacherA])->assertForbidden();
        $this->asWeb('admissions');
        $this->get($path)->assertForbidden();
        $this->postJson(self::URL.'/subject', $s + ['name' => 'فيزياء'])->assertForbidden();
        $this->get(self::URL.'?branch_id=2')->assertForbidden();
        $this->asWeb('supervisor');
        $this->get($path)->assertOk()->assertSee('الرياضيات')->assertSee('معلم تجريبي T-B')->assertDontSee('250.00');
    }
}
