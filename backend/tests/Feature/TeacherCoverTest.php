<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class TeacherCoverTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-21';
    private const TEACHER = 'teacher@madar.edu';
    private const SUB = 'substitute@example.test';
    private const OUTSIDER = 'otherteacher@example.test';
    private const SUP = 'supervisor@madar.edu';
    private const API = '/api/v1/teacher/cover';
    private const STAFF = '/api/v1/academic-cover';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 12, 21)->setTime(7, 30));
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

    private function teacher(string $email, string $name): int
    {
        $id = $this->employee($email, false);
        DB::table('employees')->where('id', $id)->update(['full_name' => $name]);
        DB::table('users')->insert(['email' => $email, 'name' => $name, 'branch_id' => 1, 'employee_id' => $id, 'role' => 'teacher', 'password' => Hash::make('password123')]);

        return $id;
    }

    private function cover(int $first, int $sub, string $date = self::TODAY): int
    {
        return $this->postJson(self::API.'/requests', ['kind' => 'cover', 'slot' => $first, 'date' => $date, 'teacher' => $sub, 'note' => 'عندي ظرف في التوقيت ده'])->assertCreated()->json('id');
    }

    private function swapPayload(int $first, int $second, string $date = self::TODAY): array
    {
        return ['kind' => 'swap', 'slot' => $first, 'date' => self::TODAY, 'swap_slot' => $second, 'swap_date' => $date];
    }

    public function test_cover_requires_substitute_then_supervisor_and_limits_actual_lesson_to_that_occurrence(): void
    {
        $original = $this->employee();
        $substitute = $this->teacher(self::SUB, 'المعلم البديل');
        $this->teacher(self::OUTSIDER, 'معلم آخر');
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        $b = $this->section($frame, 'ب');
        [$assignment, $subject] = $this->assign($frame, $a, $original, 'رياضيات');
        [$qualifyingAssignment] = $this->assign($frame, $b, $substitute, 'رياضيات');
        $slot = $this->existingSlot($assignment, ['starts_at' => '09:00:00', 'ends_at' => '09:45:00']);
        $main = "/api/v1/teacher/sections/$a/subjects/$subject/schedule/$slot/".self::TODAY;
        $this->web(self::TEACHER);
        $this->get('/admin')->assertOk()->assertSeeInOrder(['حصصي اليوم', 'فتح درس الحصة', 'الدروس والواجبات المنشورة'])
            ->assertSee('/admin/teacher/sections/'.$a.'/subjects/'.$subject.'/schedule/'.$slot.'/'.self::TODAY, false);
        $this->api();
        $this->postJson($main, ['revision' => 0, 'title' => 'خطة المعلم الأصلية', 'state' => 'planned'])->assertOk();
        $this->getJson(self::API."/slots/$slot/".self::TODAY)->assertOk()->assertJsonPath('teachers.0.id', $substitute);
        $id = $this->cover($slot, $substitute);
        $req = self::API."/requests/$id";
        $staff = self::STAFF."/requests/$id";
        $lesson = self::API."/lessons/$slot/".self::TODAY;
        $this->postJson("$req/accept", ['revision' => 0])->assertForbidden();
        $this->api(self::OUTSIDER);
        $this->getJson($req)->assertNotFound();
        $this->api(self::SUP);
        $this->postJson("$staff/approve", ['revision' => 0])->assertForbidden();
        $this->api(self::SUB);
        $this->getJson('/api/v1/teacher/workspace')->assertJsonPath('cover_inbox', 1);
        $this->getJson($lesson)->assertNotFound();
        $this->postJson("$req/accept", ['revision' => 0])->assertOk()->assertJsonPath('state', 'awaiting_admin');
        $this->getJson($lesson)->assertNotFound();
        $this->assertDatabaseCount('academic_occurrence_overrides', 0);
        $this->api('vice@madar.edu');
        $this->getJson($staff)->assertOk()->assertJsonPath('actions.approve', false);
        $this->postJson("$staff/approve", ['revision' => 1])->assertForbidden();
        $this->api(self::SUP);
        $this->getJson($staff)->assertOk()->assertJsonPath('actions.approve', true);
        $this->postJson("$staff/approve", ['revision' => 0])->assertUnprocessable();
        $this->postJson("$staff/approve", ['revision' => 1])->assertOk()->assertJsonPath('state', 'confirmed');
        $this->assertDatabaseHas('academic_occurrence_overrides', ['slot_id' => $slot, 'lesson_date' => self::TODAY, 'effective_employee_id' => $substitute, 'effective_grade_subject_id' => $subject]);
        $this->web(self::TEACHER);
        $this->get('/admin')->assertOk()->assertSee('ما عندك حصص في جدول اليوم.')->assertDontSee('فتح درس الحصة');
        $this->web(self::SUB);
        $this->get('/admin')->assertOk()->assertSee('تغطية أو تبديل مؤكد')->assertSee('/admin/teacher/cover/lessons/'.$slot.'/'.self::TODAY, false);
        $this->web(self::OUTSIDER);
        $this->get('/admin')->assertOk()->assertDontSee('تغطية أو تبديل مؤكد')->assertDontSee('فتح درس الحصة');
        $this->assertDatabaseCount('academic_timetable_slots', 1);
        $this->assertDatabaseHas('academic_lesson_sessions', ['title' => 'خطة المعلم الأصلية', 'state' => 'planned']);
        $this->web(self::SUP);
        $this->get('/admin/academic-cover/requests/'.$id)->assertOk()->assertSee('المعلم البديل')->assertDontSee('اعتماد التغطية');
        $this->api(self::SUB);
        $this->getJson($lesson)->assertOk()->assertJsonPath('slot.subject', 'رياضيات')->assertJsonPath('lesson', null)->assertJsonMissingPath('students');
        $this->getJson("/api/v1/teacher/sections/$a/subjects/$subject/students")->assertNotFound();
        $this->getJson(self::API."/lessons/$slot/2026-12-28")->assertNotFound();
        $this->postJson($lesson, ['revision' => 0, 'title' => 'تمرين جديد', 'state' => 'taught', 'actual_employee_id' => $original])->assertUnprocessable();
        $this->postJson($lesson, ['revision' => 0, 'title' => 'تمرين جديد', 'state' => 'planned'])->assertOk();
        $this->api();
        $this->getJson($main)->assertOk()->assertJsonPath('effectiveCover.teacher', 'المعلم البديل');
        $this->postJson($main, ['revision' => 1, 'title' => 'محاولة تعديل', 'state' => 'planned'])->assertConflict();
        $this->travelTo(now('Africa/Khartoum')->setTime(9, 20));
        $this->api(self::SUB);
        $this->postJson($lesson, ['revision' => 1, 'title' => 'تمرين جديد', 'state' => 'taught', 'actual_employee_id' => $original])->assertOk();
        $this->assertDatabaseHas('academic_cover_lesson_sessions', ['request_id' => $id, 'actual_employee_id' => $substitute, 'state' => 'taught']);
        $this->assertDatabaseCount('attendances', 0);
        $this->api(self::SUP);
        $this->getJson($staff)->assertJsonPath('cover.first.actual_teacher', 'المعلم البديل')->assertJsonPath('actions.cancel', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_cover_lesson_recorded', 'entity_id' => $id]);
    }

    public function test_different_subject_swap_changes_both_occurrences_on_peer_acceptance_only(): void
    {
        $original = $this->employee();
        $peer = $this->teacher(self::SUB, 'معلم الفيزياء');
        $f = $this->frame();
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        [$math, $sm] = $this->assign($f, $a, $original, 'رياضيات');
        [$physics, $sp] = $this->assign($f, $a, $peer, 'فيزياء');
        [$other] = $this->assign($f, $b, $peer, 'علوم');
        $first = $this->existingSlot($math, ['starts_at' => '09:00:00', 'ends_at' => '09:45:00']);
        $second = $this->existingSlot($physics, ['period_number' => 2, 'starts_at' => '09:45:00', 'ends_at' => '10:30:00']);
        $wrongSection = $this->existingSlot($other, ['period_number' => 3, 'starts_at' => '11:00:00', 'ends_at' => '11:45:00']);
        $this->api();
        $this->postJson(self::API.'/requests', $this->swapPayload($first, $wrongSection))->assertUnprocessable();
        $this->postJson(self::API.'/requests', ['kind' => 'cover', 'slot' => $first, 'date' => self::TODAY, 'teacher' => $peer])->assertUnprocessable();
        $this->getJson(self::API."/slots/$first/".self::TODAY)->assertJsonCount(1, 'swaps')->assertJsonPath('swaps.0.slot_id', $second);
        $id = $this->postJson(self::API.'/requests', $this->swapPayload($first, $second))->assertCreated()->json('id');
        $this->api(self::SUB);
        $this->postJson(self::API."/requests/$id/accept", ['revision' => 0])->assertOk()->assertJsonPath('state', 'confirmed');
        $this->assertDatabaseCount('academic_occurrence_overrides', 2);
        $this->assertDatabaseHas('academic_occurrence_overrides', ['slot_id' => $first, 'effective_employee_id' => $peer, 'effective_grade_subject_id' => $sp]);
        $this->assertDatabaseHas('academic_occurrence_overrides', ['slot_id' => $second, 'effective_employee_id' => $original, 'effective_grade_subject_id' => $sm]);
        $this->getJson(self::API."/lessons/$first/".self::TODAY)->assertOk()->assertJsonPath('slot.subject', 'فيزياء');
        $this->getJson(self::API."/lessons/$second/".self::TODAY)->assertNotFound();
        $this->api(self::SUP);
        $this->getJson(self::STAFF)->assertOk()->assertJsonPath('requests.data.0.kind', 'swap');
        $this->getJson(self::STAFF."/requests/$id")->assertOk()->assertJsonPath('actions.approve', false)->assertJsonPath('actions.cancel', false);
        $this->postJson(self::STAFF."/requests/$id/cancel", ['revision' => 1, 'reason' => 'اختبار'])->assertForbidden();
        $this->assertDatabaseCount('academic_occurrence_overrides', 2);
    }

    public function test_approval_rechecks_cross_branch_conflicts_and_cancellation_restores_one_occurrence(): void
    {
        $original = $this->employee();
        $substitute = $this->teacher(self::SUB, 'المعلم البديل');
        $f = $this->frame();
        $g = $this->frame(2);
        $a = $this->section($f, 'أ'); $b = $this->section($f, 'ب'); $c = $this->section($g, 'أ');
        [$own] = $this->assign($f, $a, $original, 'رياضيات');
        [$qual] = $this->assign($f, $b, $substitute, 'رياضيات');
        [$remote] = $this->assign($g, $c, $substitute, 'رياضيات');
        DB::table('academic_teacher_branches')->insert(['employee_id' => $substitute, 'branch_id' => 2]);
        $slot = $this->existingSlot($own);
        $this->api();
        $id = $this->cover($slot, $substitute);
        $this->api(self::SUB);
        $this->postJson(self::API."/requests/$id/accept", ['revision' => 0])->assertOk();
        $busy = $this->existingSlot($remote, ['starts_at' => '08:25:00', 'ends_at' => '09:10:00']);
        $this->api(self::SUP);
        $path = self::STAFF."/requests/$id";
        $this->postJson("$path/approve", ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('academic_occurrence_overrides', 0);
        DB::table('academic_timetable_slots')->where('id', $busy)->delete();
        $this->postJson("$path/approve", ['revision' => 1])->assertOk();
        $this->postJson("/api/v1/academic-schedule/sections/$b/slots", $this->slotData($qual, ['room' => 'تجربة ثانية']))->assertUnprocessable();
        $this->postJson("$path/cancel", ['revision' => 2, 'reason' => 'المعلم الأساسي متاح'])->assertOk();
        $this->assertDatabaseCount('academic_occurrence_overrides', 0);
        $this->assertDatabaseHas('academic_cover_requests', ['id' => $id, 'state' => 'cancelled', 'resolution_note' => 'المعلم الأساسي متاح']);
        $this->api(self::SUB);
        $this->getJson(self::API."/lessons/$slot/".self::TODAY)->assertNotFound();
    }

    public function test_swap_rolls_back_both_legs_if_one_teacher_becomes_busy_elsewhere(): void
    {
        $original = $this->employee();
        $peer = $this->teacher(self::SUB, 'معلم الفيزياء');
        $f = $this->frame(); $g = $this->frame(2);
        $a = $this->section($f, 'أ'); $outside = $this->section($g, 'أ');
        [$math] = $this->assign($f, $a, $original, 'رياضيات');
        [$physics] = $this->assign($f, $a, $peer, 'فيزياء');
        [$outsideAssignment] = $this->assign($g, $outside, $original, 'رياضيات');
        DB::table('academic_teacher_branches')->insert(['employee_id' => $original, 'branch_id' => 2]);
        $first = $this->existingSlot($math);
        $second = $this->existingSlot($physics, ['weekday' => 2, 'starts_at' => '09:00:00', 'ends_at' => '09:45:00']);
        $this->api();
        $id = $this->postJson(self::API.'/requests', $this->swapPayload($first, $second, '2026-12-22'))->assertCreated()->json('id');
        $conflict = $this->existingSlot($outsideAssignment, ['weekday' => 2, 'starts_at' => '09:30:00', 'ends_at' => '10:00:00']);
        $this->api(self::SUB);
        $request = self::API."/requests/$id/accept";
        $this->postJson($request, ['revision' => 0])->assertUnprocessable();
        $this->assertDatabaseCount('academic_occurrence_overrides', 0);
        $this->assertDatabaseHas('academic_cover_requests', ['id' => $id, 'state' => 'pending', 'revision' => 0]);
        DB::table('academic_timetable_slots')->where('id', $conflict)->delete();
        $this->postJson($request, ['revision' => 0])->assertOk()->assertJsonPath('state', 'confirmed');
        $this->assertDatabaseHas('academic_occurrence_overrides', ['slot_id' => $first, 'lesson_date' => self::TODAY]);
        $this->assertDatabaseHas('academic_occurrence_overrides', ['slot_id' => $second, 'lesson_date' => '2026-12-22']);
    }

}
