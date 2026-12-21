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
