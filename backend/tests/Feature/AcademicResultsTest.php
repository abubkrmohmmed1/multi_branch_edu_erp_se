<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AcademicResultsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-21';
    private const ROOT = '/api/v1/academic-results';
    private const TEACHER = 'teacher@madar.edu';
    private const STAFF = 'supervisor@madar.edu';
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

    public function test_round_release_is_atomic_and_only_linked_families_see_published_marks(): void
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $period = $this->period($f);
        $section = $this->section($f, 'أ');
        [, $math] = $this->assign($f, $section, $teacher, 'رياضيات');
        [, $physics] = $this->assign($f, $section, $teacher, 'فيزياء');
        $student = (int) DB::table('users')->where('email', 'student@madar.edu')->value('student_id');
        $different = $this->student('طالب غير مرتبط');
        DB::table('students')->where('id', $different)->update(['guardian_id' => null]);
        $this->place($section, $f[0], $student);
        $this->place($section, $f[0], $different);
        $this->api(self::STAFF);
        $round = $this->round($period, ["$section:$math", "$section:$physics"]);
        $publish = self::ROOT."/rounds/$round/publish";
        $this->getJson(self::ROOT."?round=$round")->assertOk()->assertJsonPath('totalPlanned', 2)->assertJsonPath('canPublish', false);
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertUnprocessable();
        $this->api('exam_office@madar.edu');
        $this->getJson(self::ROOT)->assertForbidden();
        $this->api();
        $m = $this->results($section, $math);
        $p = $this->results($section, $physics);
        $this->getJson($m)->assertOk()->assertJsonPath('rounds.0.name', 'الدورة الأولى');
        $mi = $this->assessment($m, $round, 'رياضيات الدورة');
        $pi = $this->assessment($p, $round, 'فيزياء الدورة');
        $this->postJson("$m/$mi/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => '٠']]])->assertOk()->assertJsonPath('revision', 1);
        $this->postJson("$m/$mi/submit", ['revision' => 1])->assertUnprocessable();
        $this->postJson("$m/$mi/marks", ['revision' => 1, 'marks' => [['student_id' => $different, 'status' => 'scored', 'score' => '49.50']]])->assertOk();
        $this->postJson("$m/$mi/submit", ['revision' => 2])->assertOk();
        $this->postJson("$m/$mi/marks", ['revision' => 3, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => 10]]])->assertConflict();
        $this->postJson("$p/$pi/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'absent'], ['student_id' => $different, 'status' => 'scored', 'score' => 39]]])->assertOk();
        $this->postJson("$p/$pi/submit", ['revision' => 1])->assertOk();
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertForbidden();
        $this->api(self::STAFF);
        $this->postJson($this->sheet($section, $math, $mi).'/approve', ['revision' => 3])->assertOk()->assertJsonPath('state', 'approved');
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertUnprocessable();
        $this->api('guardian@madar.edu');
        $this->getJson(self::PORTAL)->assertOk()->assertJsonCount(0, 'published_results');
        $this->api(self::STAFF);
        $this->postJson($this->sheet($section, $physics, $pi).'/approve', ['revision' => 2])->assertOk();
        $this->getJson(self::ROOT."?round=$round&section=$section")->assertOk()->assertJsonPath('canPublish', true);
        $this->api('student@madar.edu');
        $this->getJson(self::PORTAL)->assertOk()->assertJsonCount(0, 'published_results');
        $this->api(self::STAFF);
        $this->postJson($publish, ['revision' => 0])->assertUnprocessable();
        $this->getJson(self::ROOT."/rounds/$round/sections/$section/report")->assertNotFound();
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertOk();
        $this->getJson(self::ROOT."/rounds/$round/sections/$section/report")->assertOk()->assertJsonCount(2, 'students');
        $this->web(self::STAFF);
        $this->get("/admin/academic-results/rounds/$round/sections/$section/report")->assertOk()->assertSee('طباعة تقرير الفصل')->assertSee('غائب');
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_exam_round_published', 'entity_id' => $round, 'branch_id' => 1]);
        $this->api('guardian@madar.edu');
        $visible = $this->getJson(self::PORTAL)->assertOk()->assertJsonCount(2, 'published_results')->json('published_results');
        $this->assertSame([$student], array_values(array_unique(array_column($visible, 'student_id'))));
        $bySubject = collect($visible)->keyBy('subject');
        $this->assertSame('0', $bySubject['رياضيات']['score']);
        $this->assertSame('absent', $bySubject['فيزياء']['status']);
        $this->assertNull($bySubject['فيزياء']['score']);
        $this->api('student@madar.edu');
        $this->getJson(self::PORTAL)->assertOk()->assertJsonCount(2, 'published_results');
    }

    public function test_round_plan_scope_and_assessment_date_roster_are_enforced(): void
    {
        $teacher = $this->employee();
        $f = $this->frame(); $f2 = $this->frame(2);
        $a = $this->section($f, 'أ'); $b = $this->section($f, 'ب'); $foreign = $this->section($f2, 'أ');
        [, $math] = $this->assign($f, $a, $teacher, 'رياضيات');
        [, $physics] = $this->assign($f, $a, $teacher, 'فيزياء');
        [, $foreignSubject] = $this->assign($f2, $foreign, $teacher, 'رياضيات');
        $student = $this->student('طالب انتقل'); $other = $this->student('طالب فصل آخر');
        $this->place($a, $f[0], $student, '2026-11-01', '2026-12-19', 'ended');
        $this->place($b, $f[0], $student, '2026-12-19');
        $this->place($b, $f[0], $other);
        $this->api(self::STAFF);
        $period = $this->period($f); $period2 = $this->period($f2);
        $base = ['period_id' => $period, 'name' => 'اختبار', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-24'];
        $this->postJson(self::ROOT.'/rounds', $base + ['subjects' => ["$foreign:$foreignSubject"]])->assertUnprocessable();
        $this->postJson(self::ROOT.'/rounds', array_replace($base, ['period_id' => $period2, 'subjects' => ["$foreign:$foreignSubject"]]))->assertNotFound();
        $round = $this->round($period, ["$a:$math"]);
        $this->api();
        $mathUrl = $this->results($a, $math);
        $this->getJson($this->results($b, $math))->assertNotFound();
        $this->postJson($this->results($a, $physics), ['round_id' => $round, 'title' => 'غير مخطط', 'assessed_on' => self::TODAY, 'max_score' => 50])->assertNotFound();
        $this->postJson($mathUrl, ['round_id' => $round, 'title' => 'تاريخ آخر', 'assessed_on' => '2026-12-09', 'max_score' => 50])->assertUnprocessable();
        $assessment = $this->assessment($mathUrl, $round, 'كشف مؤرخ', '2026-12-17');
        $this->getJson("$mathUrl/$assessment")->assertJsonCount(1, 'students')->assertJsonPath('students.0.student_id', $student);
        $this->postJson("$mathUrl/$assessment/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => '50.51']]])->assertUnprocessable();
        $this->postJson("$mathUrl/$assessment/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => '42.25'], ['student_id' => $other, 'status' => 'scored', 'score' => 2]]])->assertUnprocessable();
        $this->assertDatabaseCount('academic_result_marks', 0);
        $this->postJson("$mathUrl/$assessment/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => '42.25']]])->assertOk();
        $this->postJson("$mathUrl/$assessment/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'absent']]])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson("$mathUrl/$assessment/submit", ['revision' => 1])->assertOk();
        $this->api(self::STAFF);
        $this->postJson(self::ROOT."/rounds/$round/plan", ['revision' => 0, 'subjects' => ["$a:$physics"]])->assertUnprocessable();
        $this->postJson(self::ROOT."/rounds/$round/plan", ['revision' => 0, 'subjects' => ["$a:$math", "$a:$physics"]])->assertOk();
        $this->postJson($this->sheet($a, $math, $assessment).'/approve', ['revision' => 2])->assertOk();
        $this->postJson($this->sheet($a, $math, $assessment).'/return', ['revision' => 3, 'note' => 'راجع الدرجة'])->assertOk();
        $this->api();
        $this->getJson("$mathUrl/$assessment")->assertJsonPath('assessment.review_note', 'راجع الدرجة');
    }

    public function test_filtering_to_one_section_cannot_release_a_round_with_another_section_pending(): void
    {
        $teacher = $this->employee();
        $f = $this->frame();
        $period = $this->period($f);
        $a = $this->section($f, 'أ');
        $b = $this->section($f, 'ب');
        [, $math] = $this->assign($f, $a, $teacher, 'رياضيات');
        $this->assign($f, $b, $teacher, 'رياضيات');
        $studentA = $this->student('تجربة الفصل ألف');
        $studentB = $this->student('تجربة الفصل باء');
        $this->place($a, $f[0], $studentA);
        $this->place($b, $f[0], $studentB);
        $this->api(self::STAFF);
        $round = $this->round($period, ["$a:$math", "$b:$math"]);
        $publish = self::ROOT."/rounds/$round/publish";
        foreach ([[$a, $studentA], [$b, $studentB]] as [$section, $student]) {
            $this->api();
            $path = $this->results($section, $math);
            $id = $this->assessment($path, $round, 'امتحان الرياضيات');
            $this->postJson("$path/$id/marks", ['revision' => 0, 'marks' => [['student_id' => $student, 'status' => 'scored', 'score' => 20]]])->assertOk();
            $this->postJson("$path/$id/submit", ['revision' => 1])->assertOk();
            $this->api(self::STAFF);
            $this->postJson($this->sheet($section, $math, $id).'/approve', ['revision' => 2])->assertOk();
            $response = $this->getJson(self::ROOT."?round=$round&section=$a")->assertOk()->assertJsonPath('totalPlanned', 2)->assertJsonCount(1, 'assessments.data');
            $response->assertJsonPath('canPublish', $section === $b);
            if ($section === $a) {
                $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertUnprocessable();
            }
        }
        $this->postJson($publish, ['revision' => 0, 'confirm' => true])->assertOk();
        $timestamp = DB::table('academic_exam_rounds')->where('id', $round)->value('published_at');
        $this->assertNotNull($timestamp);
        $this->assertSame(2, DB::table('academic_result_assessments')->where(['round_id' => $round, 'state' => 'published', 'published_at' => $timestamp])->count());
    }

}
