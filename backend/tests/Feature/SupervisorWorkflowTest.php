<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SupervisorWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-21';
    private const ROOT = '/api/v1/academic-results';
    private const TEACHER = 'teacher@madar.edu';
    private const STAFF = 'supervisor@madar.edu';
    private const OFFICE = 'exam_office@madar.edu';
    private const SCOPE = '/api/v1/supervisor-sections';
    private const PORTAL = '/api/v1/portal/overview';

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

    private array $tokens = [];

    private function api(string $email = self::TEACHER): void
    {
        $this->tokens[$email] ??= $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123'])->assertOk()->json('token');
        $this->withToken($this->tokens[$email]);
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

    private function period(array $frame, string $name = 'الفترة الأولى'): int
    {
        return DB::table('academic_periods')->insertGetId(['branch_year_id' => $frame[1], 'name' => $name, 'starts_on' => '2026-09-01', 'ends_on' => '2027-01-31']);
    }

    private function round(int $period, array $subjects, string $name = 'الدورة الأولى'): int
    {
        return $this->postJson(self::ROOT.'/rounds', ['period_id' => $period, 'name' => $name, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-24', 'subjects' => $subjects])->assertCreated()->json('round');
    }

    private function results(int $section, int $subject): string
    {
        return "/api/v1/teacher/sections/$section/subjects/$subject/results";
    }

    private function sheet(int $section, int $subject, int $id): string
    {
        return self::ROOT."/sections/$section/subjects/$subject/$id";
    }

    private function assessment(string $url, int $round, string $name, string $date = self::TODAY): int
    {
        return $this->postJson($url, ['round_id' => $round, 'title' => $name, 'assessed_on' => $date, 'max_score' => '50.50'])->assertCreated()->json('id');
    }

    private function supervisorId(string $email = self::STAFF): int
    {
        return (int) DB::table('users')->where('email', $email)->value('id');
    }

    private function secondSupervisor(): string
    {
        $row = (array) DB::table('users')->where('email', self::STAFF)->first();
        unset($row['id']);
        DB::table('users')->insert(array_replace($row, ['email' => 'supervisor2@madar.edu', 'name' => 'مشرف تاني']));

        return 'supervisor2@madar.edu';
    }

    private function assignSection(int $section, string $supervisor = self::STAFF, string $by = 'admin@madar.edu'): void
    {
        $this->api($by);
        $this->postJson(self::SCOPE."/sections/$section", ['supervisor' => $this->supervisorId($supervisor)])->assertOk();
    }

    private function enable(bool $on = true): \Illuminate\Testing\TestResponse
    {
        $this->api('admin@madar.edu');

        return $this->postJson(self::SCOPE.'/workflow', ['branch' => 1, 'enabled' => $on, 'confirm' => true]);
    }

    /** @return array{period:int, a:int, b:int, math:int, students:array<int,int>} */
    private function school(): array
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $period = $this->period($f);
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        [, $math] = $this->assign($f, $a, $teacher, 'رياضيات');
        $this->assign($f, $b, $teacher, 'رياضيات');
        $students = [$a => $this->student('طالب ألف'), $b => $this->student('طالب باء')];
        foreach ($students as $section => $student) {
            $this->place($section, $f[0], $student);
        }

        return ['frame' => $f, 'period' => $period, 'a' => $a, 'b' => $b, 'math' => $math, 'students' => $students];
    }

    private function submitted(int $section, int $subject, int $round, int $student): int
    {
        $this->api();
        $path = $this->results($section, $subject);
        $id = $this->assessment($path, $round, 'امتحان '.$section);
        $this->postJson("$path/$id/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => 20]]])->assertOk();
        $this->postJson("$path/$id/submit", ['revision' => 1])->assertOk();

        return $id;
    }

    public function test_director_and_vice_principal_assign_sections_only_inside_their_scope(): void
    {
        $s = $this->school();
        $other = $this->frame(2);
        $foreign = $this->section($other, 'أ');
        $body = ['supervisor' => $this->supervisorId()];
        foreach ([self::STAFF, self::OFFICE, 'khartoum@madar.edu', self::TEACHER] as $email) {
            if (! DB::table('users')->where('email', $email)->exists()) {
                continue;
            }
            $this->api($email);
            $this->postJson(self::SCOPE."/sections/{$s['a']}", $body)->assertForbidden();
            $this->getJson(self::SCOPE)->assertForbidden();
        }
        $this->api('vice@madar.edu');
        $this->postJson(self::SCOPE."/sections/$foreign", $body)->assertNotFound();
        $this->postJson(self::SCOPE."/sections/{$s['a']}", ['supervisor' => $this->supervisorId(self::OFFICE)])->assertUnprocessable();
        $this->postJson(self::SCOPE."/sections/{$s['a']}", $body)->assertOk();
        $this->getJson(self::SCOPE)->assertOk()->assertJsonPath('canToggle', false)->assertJsonCount(1, 'branches');
        $this->postJson(self::SCOPE.'/workflow', ['branch' => 1, 'enabled' => true, 'confirm' => true])->assertForbidden();
        $this->assertDatabaseCount('academic_supervisor_sections', 1);
        $this->postJson(self::SCOPE."/sections/{$s['a']}/supervisors/{$this->supervisorId()}/remove")->assertOk();
        $this->assertDatabaseCount('academic_supervisor_sections', 0);
    }

    public function test_nothing_changes_until_enabled_and_enabling_names_uncovered_sections(): void
    {
        $s = $this->school();
        $this->api(self::OFFICE);
        $this->getJson(self::ROOT)->assertForbidden();
        $this->assignSection($s['a']);
        $this->enable()->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->api(self::STAFF);
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('canPlan', true)->assertJsonCount(2, 'sections');
        $this->assignSection($s['b']);
        $this->enable()->assertOk();
        $this->api(self::OFFICE);
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('canPlan', true);
        $this->enable(false)->assertOk();
        $this->api(self::OFFICE);
        $this->getJson(self::ROOT)->assertForbidden();
    }

    public function test_scoped_supervisors_approve_their_own_sections_and_only_exam_office_publishes_the_whole_round(): void
    {
        $s = $this->school();
        ['a' => $a, 'b' => $b, 'math' => $math] = $s;
        $second = $this->secondSupervisor();
        $this->assignSection($a);
        $this->assignSection($b, $second, 'vice@madar.edu');
        $this->enable()->assertOk();
        $plan = ['period_id' => $s['period'], 'name' => 'دورة', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-24'];

        $this->api(self::STAFF);
        $this->postJson(self::ROOT.'/rounds', $plan + ['subjects' => ["$a:$math", "$b:$math"]])->assertForbidden();
        $this->api(self::OFFICE);
        $this->postJson(self::ROOT.'/rounds', $plan + ['subjects' => ["$a:$math"]])->assertUnprocessable()->assertJsonValidationErrors('subjects');
        $this->assertDatabaseCount('academic_exam_rounds', 0);
        $round = $this->round($s['period'], ["$a:$math", "$b:$math"]);

        $first = $this->submitted($a, $math, $round, $s['students'][$a]);
        $other = $this->submitted($b, $math, $round, $s['students'][$b]);
        $publish = self::ROOT."/rounds/$round/publish";

        $this->api(self::STAFF);
        $this->getJson(self::ROOT."?round=$round")->assertOk()->assertJsonCount(1, 'assessments.data')->assertJsonCount(1, 'sections')
            ->assertJsonPath('totalPlanned', 1)->assertJsonPath('canPublish', false)->assertJsonPath('canPlan', false);
        $this->getJson($this->sheet($b, $math, $other))->assertForbidden();
        $this->postJson($this->sheet($b, $math, $other).'/approve', ['revision' => 2])->assertForbidden();
        $this->getJson(self::ROOT."/rounds/$round/sections/$b/students")->assertForbidden();
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertForbidden();
        $this->getJson($this->sheet($a, $math, $first))->assertOk()->assertJsonPath('canReview', true);
        $this->postJson($this->sheet($a, $math, $first).'/approve', ['revision' => 2])->assertOk();

        $this->api(self::OFFICE);
        $this->getJson(self::ROOT."?round=$round")->assertOk()->assertJsonPath('totalPlanned', 2)->assertJsonPath('approved', 1)->assertJsonPath('canPublish', false);
        $this->getJson($this->sheet($b, $math, $other))->assertOk()->assertJsonPath('canReview', false);
        $this->postJson($this->sheet($b, $math, $other).'/approve', ['revision' => 2])->assertForbidden();
        $this->postJson($this->sheet($a, $math, $first).'/return', ['revision' => 3, 'note' => 'x'])->assertForbidden();
        $this->postJson($this->results($b, $math)."/$other/marks", ['revision' => 2, 'marks' => [['student_id' => $s['students'][$b], 'status' => 'absent']]])->assertForbidden();
        $list = $this->getJson(self::ROOT."/rounds/$round/sections/$b/students")->assertOk()->assertJsonCount(1, 'students')->json();
        $this->assertSame(['full_name', 'academic_code'], array_keys($list['students'][0]));
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertUnprocessable();

        $this->api($second);
        $this->postJson($this->sheet($b, $math, $other).'/approve', ['revision' => 2])->assertOk();
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertForbidden();
        $this->api(self::OFFICE);
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertOk();
        $this->assertSame(2, DB::table('academic_result_assessments')->where(['round_id' => $round, 'state' => 'published'])->count());
    }

    public function test_a_section_added_after_the_round_blocks_publication_until_it_is_planned(): void
    {
        $s = $this->school();
        ['a' => $a, 'b' => $b, 'math' => $math] = $s;
        $this->assignSection($a);
        $this->assignSection($b);
        $this->enable()->assertOk();
        $this->api(self::OFFICE);
        $round = $this->round($s['period'], ["$a:$math", "$b:$math"]);
        foreach ([[$a, $this->submitted($a, $math, $round, $s['students'][$a])], [$b, $this->submitted($b, $math, $round, $s['students'][$b])]] as [$section, $id]) {
            $this->api(self::STAFF);
            $this->postJson($this->sheet($section, $math, $id).'/approve', ['revision' => 2])->assertOk();
        }
        $this->section($s['frame'], 'ج');
        $this->api(self::OFFICE);
        $this->getJson(self::ROOT."?round=$round")->assertOk()->assertJsonPath('canPublish', false);
        $this->postJson(self::ROOT."/rounds/$round/publish", ['revision' => 0, 'confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('subjects');
    }

    public function test_web_screens_follow_the_same_roles(): void
    {
        $s = $this->school();
        ['a' => $a, 'b' => $b, 'math' => $math] = $s;
        $this->web('vice@madar.edu');
        $this->get('/admin/supervisor-sections')->assertOk()->assertSee('ما عنده مشرف')->assertSee('التفعيل من المدير العام');
        $this->post("/admin/supervisor-sections/sections/$a", ['supervisor' => $this->supervisorId()])->assertRedirect();
        $this->assignSection($b, $this->secondSupervisor());
        $this->enable()->assertOk();
        $this->api(self::OFFICE);
        $round = $this->round($s['period'], ["$a:$math", "$b:$math"]);
        $this->web(self::OFFICE);
        $this->get('/admin/academic-results')->assertOk()->assertSee('طلاب ومواد الدورة')->assertSee('نشر الدورة كاملة')->assertSee('تجهيز دورة امتحانات جديدة');
        $this->get("/admin/academic-results/rounds/$round/sections/$a/students")->assertOk()->assertSee('طالب ألف')->assertDontSee('طالب باء');
        $this->get('/admin/supervisor-sections')->assertForbidden();
        $this->web(self::STAFF);
        $this->get('/admin/academic-results')->assertOk()->assertSee('حالة الكشوف')->assertDontSee('تجهيز دورة امتحانات جديدة')->assertDontSee('طالب باء');
        $this->get("/admin/academic-results/rounds/$round/sections/$b/students")->assertForbidden();
    }

    public function test_director_keeps_legacy_actions_only_while_the_workflow_is_off(): void
    {
        $s = $this->school();
        ['a' => $a, 'b' => $b, 'math' => $math] = $s;
        $this->api('admin@madar.edu');
        $round = $this->round($s['period'], ["$a:$math", "$b:$math"]);
        $sheets = [$a => $this->submitted($a, $math, $round, $s['students'][$a]), $b => $this->submitted($b, $math, $round, $s['students'][$b])];
        $this->api('admin@madar.edu');
        $this->postJson($this->sheet($a, $math, $sheets[$a]).'/approve', ['revision' => 2])->assertOk();
        $this->assignSection($a);
        $this->assignSection($b);
        $this->enable()->assertOk();

        $this->api('admin@madar.edu');
        $plan = ['period_id' => $s['period'], 'name' => 'دورة تانية', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-24', 'subjects' => ["$a:$math", "$b:$math"]];
        $this->postJson(self::ROOT.'/rounds', $plan)->assertForbidden();
        $this->postJson(self::ROOT."/rounds/$round/plan", ['revision' => 0, 'subjects' => $plan['subjects']])->assertForbidden();
        $this->postJson($this->sheet($b, $math, $sheets[$b]).'/approve', ['revision' => 2])->assertForbidden();
        $this->postJson($this->sheet($a, $math, $sheets[$a]).'/return', ['revision' => 3, 'note' => 'x'])->assertForbidden();
        $this->getJson($this->sheet($b, $math, $sheets[$b]))->assertOk()->assertJsonPath('canReview', false);
        $this->api(self::STAFF);
        $this->postJson($this->sheet($b, $math, $sheets[$b]).'/approve', ['revision' => 2])->assertOk();
        $this->api('admin@madar.edu');
        $this->getJson(self::ROOT."?round=$round")->assertOk()->assertJsonPath('canPlan', false)->assertJsonPath('scoped', false)->assertJsonPath('canPublish', false)->assertJsonPath('approved', 2);
        $this->postJson(self::ROOT."/rounds/$round/publish", ['revision' => 0, 'confirm' => true])->assertForbidden();
        $this->web();
        $this->get('/admin/academic-results')->assertOk()->assertSee('متابعة فقط')->assertDontSee('تجهيز دورة امتحانات جديدة')->assertDontSee('نشر الدورة كاملة');

        $this->enable(false)->assertOk();
        $this->api('admin@madar.edu');
        $this->postJson(self::ROOT."/rounds/$round/publish", ['revision' => 0, 'confirm' => true])->assertOk();
    }
}
