<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AcademicScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-21';

    private const ADMIN = '/admin/academic-schedule';

    private const TEACHER = 'teacher@madar.edu';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 12, 21)->setTime(11, 0));
        $this->seed(InitialErpSeeder::class);
    }

    private function web(string $email = 'admin@madar.edu'): void
    {
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', $email)->value('id')]);
    }

    private function api(string $email = self::TEACHER): void
    {
        $response = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123'])->assertOk();
        $this->withToken($response->json('token'));
    }

    private function employee(string $code = 'TEACH-A', bool $link = true): int
    {
        $id = DB::table('employees')->insertGetId(['branch_id' => 1, 'employee_code' => $code, 'full_name' => $link ? 'معلم الرياضيات' : 'معلم الفيزياء',
            'job_title' => 'معلم', 'role_code' => 'teacher', 'contract_type' => 'full_time', 'basic_salary' => 100, 'hire_date' => '2026-01-01', 'status' => 'active']);
        if ($link) {
            DB::table('users')->where('email', self::TEACHER)->update(['employee_id' => $id]);
        }

        return $id;
    }

    private function frame(int $branch = 1, string $name = '2026-2027', string $state = 'active'): array
    {
        DB::table('academic_years')->insertOrIgnore(['name' => $name]);
        $year = DB::table('academic_years')->where('name', $name)->value('id');
        $by = DB::table('academic_branch_years')->insertGetId(['year_id' => $year, 'branch_id' => $branch, 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-15', 'state' => $state]);
        if ($state === 'active') {
            DB::table('academic_active_years')->insert(['branch_id' => $branch, 'branch_year_id' => $by]);
        }
        $grade = DB::table('grade_levels')->insertGetId(['branch_id' => $branch, 'name' => "الثالث تجريبي $branch $name", 'stage' => 'عام', 'is_active' => true]);

        return [$year, $by, $grade];
    }

    private function section(array $f, string $name): int
    {
        return DB::table('academic_sections')->insertGetId(['branch_year_id' => $f[1], 'grade_id' => $f[2], 'name' => $name]);
    }

    private function assign(array $f, int $section, int $employee, string $subject): array
    {
        DB::table('academic_subjects')->insertOrIgnore(['name' => $subject]);
        $m = DB::table('academic_subjects')->where('name', $subject)->value('id');
        DB::table('academic_grade_subjects')->insertOrIgnore(['branch_year_id' => $f[1], 'grade_id' => $f[2], 'subject_id' => $m]);
        $gs = DB::table('academic_grade_subjects')->where(['branch_year_id' => $f[1], 'grade_id' => $f[2], 'subject_id' => $m])->value('id');
        $assignment = DB::table('academic_teaching_assignments')->insertGetId(['section_id' => $section, 'grade_subject_id' => $gs, 'employee_id' => $employee, 'starts_on' => '2026-11-01', 'ends_before' => '2027-06-16']);

        return [$assignment, $gs];
    }

    private function slotData(int $assignment, array $overrides = []): array
    {
        return array_replace(['assignment' => $assignment, 'weekday' => 1, 'period_number' => 1, 'starts_at' => '08:00', 'ends_at' => '08:45', 'room' => 'القاعة 1',
            'starts_on' => self::TODAY, 'ends_before' => '2027-02-15'], $overrides);
    }

    private function existingSlot(int $assignment, array $overrides = []): int
    {
        $data = $this->slotData($assignment, $overrides);
        unset($data['assignment']);

        return DB::table('academic_timetable_slots')->insertGetId($data + ['teaching_assignment_id' => $assignment, 'room_key' => 'القاعة 1']);
    }

    private function teacherUrl(int $section, int $subject, string $extra = ''): string
    {
        return "/api/v1/teacher/sections/$section/subjects/$subject/schedule".$extra;
    }

    private function place(int $section, int $year, int $student, string $from = '2026-11-01', ?string $to = null, string $state = 'current'): void
    {
        DB::table('academic_enrollments')->insertOrIgnore(['year_id' => $year, 'student_id' => $student]);
        $en = DB::table('academic_enrollments')->where(['year_id' => $year, 'student_id' => $student])->value('id');
        DB::table('academic_placements')->insert(['enrollment_id' => $en, 'section_id' => $section, 'starts_on' => $from, 'ends_before' => $to, 'state' => $state]);
    }

    private function student(string $name, int $branch = 1): int
    {
        $base = (array) DB::table('students')->first();
        unset($base['id']);

        return DB::table('students')->insertGetId(array_replace($base, ['branch_id' => $branch, 'full_name' => $name, 'academic_code' => $name, 'status' => 'active']));
    }

    public function test_branch_staff_scope_and_admin_timetable_conflicts_use_dates_times_and_real_assignments(): void
    {
        $teacher = $this->employee();
        $other = $this->employee('TEACH-B', false);
        $f = $this->frame();
        $g = $this->frame(2);
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        $c = $this->section($g, 'ب');
        [$math] = $this->assign($f, $a, $teacher, 'رياضيات');
        [$english] = $this->assign($f, $b, $other, 'إنجليزي');
        [$cross] = $this->assign($g, $c, $teacher, 'رياضيات');
        DB::table('academic_teacher_branches')->insert(['employee_id' => $teacher, 'branch_id' => 2]);
        $aUrl = self::ADMIN."/sections/$a/slots";
        $bUrl = self::ADMIN."/sections/$b/slots";
        $cUrl = self::ADMIN."/sections/$c/slots";
        $this->web('vice@madar.edu');
        $this->get(self::ADMIN.'?branch=2')->assertNotFound();
        $this->postJson($cUrl, $this->slotData($cross))->assertNotFound();
        $this->get(self::ADMIN."?branch=1&section=$a")->assertOk()->assertSee('إضافة حصة أسبوعية')->assertSee('رياضيات');
        $this->postJson($aUrl, $this->slotData($english))->assertNotFound();
        $this->post($aUrl, $this->slotData($math))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($aUrl, $this->slotData($math, ['starts_at' => '09:00', 'ends_at' => '09:30']))->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->postJson($bUrl, $this->slotData($english, ['room' => '  القاعة  1 ']))->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->post($bUrl, $this->slotData($english, ['starts_at' => '08:45', 'ends_at' => '09:25']))->assertRedirect()->assertSessionHasNoErrors();
        $this->web();
        $this->postJson($cUrl, $this->slotData($cross, ['period_number' => 3, 'starts_at' => '08:15', 'ends_at' => '08:30']))->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->post($cUrl, $this->slotData($cross, ['period_number' => 3, 'starts_at' => '10:15', 'ends_at' => '10:30']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($aUrl, $this->slotData($math, ['starts_on' => '2027-02-15', 'ends_before' => '2027-03-15']))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($aUrl, $this->slotData($math, ['starts_on' => '2027-01-05', 'ends_before' => '2027-01-06']))->assertUnprocessable()->assertJsonValidationErrors('academic');
        $this->assertDatabaseCount('academic_timetable_slots', 4);
        $this->assertDatabaseCount('timetable_slots', 0);
    }

    public function test_teacher_uses_only_their_own_scheduled_section_and_subject_even_when_sharing_a_pair(): void
    {
        $teacher = $this->employee();
        $other = $this->employee('TEACH-B', false);
        $f = $this->frame();
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        [$math,$sMath] = $this->assign($f, $a, $teacher, 'رياضيات');
        [$coMath] = $this->assign($f, $a, $other, 'رياضيات');
        [$physics,$sPhysics] = $this->assign($f, $b, $teacher, 'فيزياء');
        $slot = $this->existingSlot($math);
        $otherSlot = $this->existingSlot($coMath, ['period_number' => 3]);
        $phySlot = $this->existingSlot($physics);
        $this->api();
        $this->getJson('/api/v1/teacher/workspace')->assertJsonPath('tools.schedule', true);
        $this->getJson($this->teacherUrl($a, $sMath))->assertJsonCount(1, 'slots')->assertJsonPath('slots.0.id', $slot);
        $this->getJson($this->teacherUrl($a, $sPhysics))->assertNotFound();
        $this->getJson($this->teacherUrl($a, $sMath, "/$otherSlot/".self::TODAY))->assertNotFound();
        $this->postJson($this->teacherUrl($b, $sPhysics, "/$phySlot/2026-12-22"), ['revision' => 0, 'marks' => []])->assertNotFound();
        $this->getJson($this->teacherUrl($a, $sMath, "/$slot/2026-13-41"))->assertNotFound();
        $this->getJson($this->teacherUrl($a, $sMath, "/$slot/2026-12-28"))->assertNotFound();
        $this->getJson('/api/v1/timetables')->assertForbidden();
        $this->web(self::TEACHER);
        $this->get(self::ADMIN)->assertForbidden();
        $this->get("/admin/teacher/sections/$a/subjects/$sMath/schedule")->assertOk()->assertSee('الجدول ودرس الحصة')->assertDontSee('معلم الفيزياء');
        DB::table('academic_teaching_assignments')->where('id', $math)->update(['ends_before' => self::TODAY]);
        $this->getJson($this->teacherUrl($a, $sMath))->assertNotFound();
    }

    private function duty(int $section, string $email = self::TEACHER, string $from = '2026-12-07'): int
    {
        return DB::table('academic_attendance_duties')->insertGetId(['section_id' => $section, 'user_id' => DB::table('users')->where('email', $email)->value('id'),
            'starts_on' => $from, 'ends_before' => '2027-03-01']);
    }

    public function test_duty_recording_uses_one_daily_row_dated_placements_and_audited_admin_corrections(): void
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        [$assignment,$subject] = $this->assign($f, $a, $teacher, 'رياضيات');
        $slot = $this->existingSlot($assignment, ['starts_on' => '2026-12-01']);
        $this->duty($a);
        $previousStudent = $this->student('طالب انتقل', 2);
        $laterStudent = $this->student('طالب جديد');
        $otherStudent = $this->student('طالب فصل ثاني');
        $this->place($a, $f[0], $previousStudent, '2026-11-01', self::TODAY, 'ended');
        $this->place($a, $f[0], $laterStudent, self::TODAY);
        $this->place($b, $f[0], $otherStudent);
        $old = "/api/v1/attendance-duty/sections/$a/2026-12-14";
        $today = "/api/v1/attendance-duty/sections/$a/".self::TODAY;
        $this->api();
        $this->getJson($old)->assertOk()->assertJsonCount(1, 'students')->assertJsonPath('students.0.id', $previousStudent)->assertJsonPath('students.0.status', null);
        $this->getJson($today)->assertOk()->assertJsonCount(1, 'students')->assertJsonPath('students.0.id', $laterStudent);
        $this->postJson($today, ['revision' => 0, 'marks' => [['student_id' => $laterStudent, 'status' => 'present'], ['student_id' => $otherStudent, 'status' => 'absent']]])->assertUnprocessable();
        $this->assertDatabaseCount('attendances', 0);
        $adminSheet = self::ADMIN."/sections/$a/attendance/2026-12-14";
        $this->web('vice@madar.edu');
        $this->postJson($adminSheet, ['revision' => 0, 'statuses' => [$previousStudent => 'absent']])->assertUnprocessable();
        $this->postJson($old, ['revision' => 0, 'marks' => [['student_id' => $previousStudent, 'status' => 'late']]])->assertOk()->assertJsonPath('changed', 1);
        $this->postJson($old, ['revision' => 0, 'marks' => [['student_id' => $previousStudent, 'status' => 'absent']]])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->getJson($today)->assertJsonPath('students.0.status', null);
        $this->get($adminSheet)->assertOk()->assertSee('طالب انتقل')->assertDontSee('طالب جديد');
        $this->post($adminSheet, ['revision' => 1, 'statuses' => [$previousStudent => 'excused']])->assertRedirect($adminSheet);
        $this->getJson($old)->assertJsonPath('revision', 2)->assertJsonPath('students.0.status', 'excused');
        $lessonUrl = $this->teacherUrl($a, $subject, "/$slot/2026-12-14");
        $this->getJson($lessonUrl)->assertJsonPath('students.0.status', 'excused')->assertJsonMissingPath('students.0.id');
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', ['student_id' => $previousStudent, 'attendance_date' => '2026-12-14', 'parent_notified' => false]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_daily_attendance_saved', 'actor_role' => 'vice_principal']);
        DB::table('academic_branch_years')->where('id', $f[1])->update(['state' => 'closed']);
        $this->get($adminSheet)->assertOk()->assertSee('الكشف للعرض فقط');
        $this->postJson($adminSheet, ['revision' => 2, 'statuses' => [$previousStudent => 'absent']])->assertForbidden();
        $this->getJson($old)->assertNotFound();
    }

    public function test_assigned_teacher_prepares_and_marks_taught_without_creating_attendance(): void
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $a = $this->section($f, 'أ');
        [$assignment,$subject] = $this->assign($f, $a, $teacher, 'رياضيات');
        $slot = $this->existingSlot($assignment);
        $url = $this->teacherUrl($a, $subject, "/$slot/".self::TODAY);
        $this->api();
        $this->postJson($url, ['revision' => 0, 'title' => 'درس النهايات', 'state' => 'planned', 'actual_employee_id' => 999])->assertOk();
        $this->assertDatabaseHas('academic_lesson_sessions', ['slot_id' => $slot, 'actual_employee_id' => null, 'state' => 'planned']);
        $this->postJson($url, ['revision' => 1, 'title' => 'درس النهايات', 'state' => 'taught', 'actual_employee_id' => 999])->assertOk();
        $this->getJson($url)->assertJsonPath('lesson.actual_teacher', 'معلم الرياضيات');
        $this->assertDatabaseHas('academic_lesson_sessions', ['slot_id' => $slot, 'actual_employee_id' => $teacher, 'state' => 'taught']);
        $this->assertDatabaseCount('attendances', 0);
        $this->postJson($url, ['revision' => 0, 'title' => 'تغيير قديم', 'state' => 'taught'])->assertUnprocessable();
        $this->postJson($url, ['revision' => 2, 'title' => 'درس النهايات', 'state' => 'planned'])->assertUnprocessable();
        $this->web();
        $end = self::ADMIN."/slots/$slot/end";
        $this->postJson($end, ['ends_before' => self::TODAY])->assertUnprocessable();
        $this->post($end, ['ends_before' => '2026-12-22'])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($url)->assertJsonPath('lesson.state', 'taught');
    }

    public function test_branch_admin_designates_one_officer_per_period_and_one_officer_can_cover_multiple_sections(): void
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $crossFrame = $this->frame(2);
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        $cross = $this->section($crossFrame, 'ج');
        $sup = DB::table('users')->where('email', 'supervisor@madar.edu')->value('id');
        $teacherId = DB::table('users')->where('email', self::TEACHER)->value('id');
        $this->web('vice@madar.edu');
        $assign = ['officer' => $sup, 'starts_on' => self::TODAY, 'ends_before' => '2027-02-01'];
        $this->post(self::ADMIN."/sections/$a/duty", $assign)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ADMIN."/sections/$b/duty", $assign)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(self::ADMIN."/sections/$a/duty", array_replace($assign, ['officer' => $teacherId]))->assertUnprocessable();
        $this->postJson(self::ADMIN."/sections/$cross/duty", $assign)->assertNotFound();
        $this->api('supervisor@madar.edu');
        $this->getJson('/api/v1/attendance-duty')->assertJsonCount(2, 'sections');
        $this->getJson("/api/v1/attendance-duty/sections/$a/".self::TODAY)->assertOk();
        $this->getJson("/api/v1/attendance-duty/sections/$cross/".self::TODAY)->assertNotFound();
        $this->getJson("/api/v1/academic-schedule/sections/$a/attendance/".self::TODAY)->assertForbidden();
        $duty = DB::table('academic_attendance_duties')->where('section_id', $a)->value('id');
        $this->post(self::ADMIN."/duties/$duty/end", ['ends_before' => self::TODAY])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ADMIN."/sections/$a/duty", array_replace($assign, ['officer' => $teacherId]))->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson("/api/v1/attendance-duty/sections/$a/".self::TODAY)->assertNotFound();
        $this->getJson('/api/v1/attendance-duty')->assertJsonCount(1, 'sections');
        $this->api();
        $this->getJson('/api/v1/teacher/workspace')->assertJsonCount(0, 'sections')->assertJsonCount(1, 'attendance_duties');
        $this->getJson("/api/v1/attendance-duty/sections/$a/".self::TODAY)->assertOk();
        $this->getJson("/api/v1/attendance-duty/sections/$b/".self::TODAY)->assertNotFound();
    }

    public function test_scoped_register_leaves_prior_legacy_mark_unchanged_and_blocks_legacy_override(): void
    {
        $this->employee();
        $f = $this->frame();
        $a = $this->section($f, 'أ');
        $this->duty($a);
        $student = $this->student('طالب سجل قديم');
        $this->place($a, $f[0], $student);
        DB::table('attendances')->insert(['branch_id' => 1, 'student_id' => $student, 'attendance_date' => self::TODAY, 'status' => 'present']);
        $this->api();
        $url = "/api/v1/attendance-duty/sections/$a/".self::TODAY;
        $this->getJson($url)->assertJsonPath('students.0.locked_mark',true)->assertJsonPath('students.0.editable',false);
        $this->postJson($url,['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'absent']]])->assertUnprocessable();
        $this->api('vice@madar.edu');
        $this->postJson('/api/v1/attendances',['student_id' => $student, 'attendance_date' => self::TODAY, 'status' => 'absent'])->assertUnprocessable();
        $this->assertDatabaseHas('attendances',['student_id' => $student, 'status' => 'present', 'academic_daily_register_id' => null]);
        $this->assertDatabaseCount('attendances',1);
    }
}
