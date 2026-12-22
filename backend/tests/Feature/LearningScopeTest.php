<?php

namespace Tests\Feature;

use App\Services\Academics\LearningDrafts;
use App\Services\Academics\LearningFiles;
use App\Services\Academics\LearningScope;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class LearningScopeTest extends TestCase
{
    use RefreshDatabase;

    private const TEACHER = 'teacher@madar.edu';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Africa/Khartoum')->setDate(2026, 12, 21)->setTime(7, 30));
        $this->seed(InitialErpSeeder::class);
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

    private function denial(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected scoped request to be denied.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_classroom_context_uses_exact_teacher_assignment_and_current_placement(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ'); $b = $this->section($frame, 'ب');
        [$math, $subject] = $this->assign($frame, $a, $employee, 'رياضيات');
        [,$physics] = $this->assign($frame, $b, $employee, 'فيزياء');
        $t = DB::table('users')->where('email', self::TEACHER)->first();
        $student = DB::table('users')->where('email', 'student@madar.edu')->first();
        $g = DB::table('users')->where('email', 'guardian@madar.edu')->first();
        $scope = app(LearningScope::class);
        $this->assertSame($subject, $scope->teacher($t,$a,$subject)->grade_subject_id);
        $this->denial(404, fn () => $scope->teacher($t,$a,$physics));
        $this->denial(404, fn () => $scope->teacher($t,$b,$subject));
        $this->assertSame((int)$student->student_id, $scope->portalStudent($g, (int)$student->student_id));
        $this->denial(404, fn () => $scope->portalStudent($g, 9001));
        $this->denial(404, fn () => $scope->portalStudent($student, 9001));
        $this->denial(403, fn () => $scope->studentOnly($g));
        $this->assertNull($scope->placement($student->student_id));
        $en = DB::table('academic_enrollments')->insertGetId(['student_id'=>$student->student_id,'year_id'=>$frame[0]]);
        $old = DB::table('academic_placements')->insertGetId(['enrollment_id'=>$en,'section_id'=>$b,'state'=>'ended','starts_on'=>'2026-09-01','ends_before'=>'2026-12-10']);
        $current = DB::table('academic_placements')->insertGetId(['enrollment_id'=>$en,'section_id'=>$a,'state'=>'current','starts_on'=>'2026-12-10']);
        DB::table('academic_current_placements')->insert(['student_id'=>$student->student_id,'placement_id'=>$current]);
        $placement = $scope->studentOnly($student);
        $this->assertSame($a, $placement->section_id);
        $this->assertSame($current, $placement->placement_id);
        $this->assertNotSame($old, $placement->placement_id);
        $this->assertTrue($scope->subjects($placement)->where('gs.id',$subject)->exists());
        DB::table('academic_teaching_assignments')->where('id', $math)->update(['ends_before' => '2026-12-21']);
        $this->denial(404, fn () => $scope->teacher($t,$a,$subject));
    }

    public function test_private_learning_files_validate_binary_and_stream_as_attachment(): void
    {
        Storage::fake('local');
        $files = app(LearningFiles::class);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==';
        $record = $files->store($png, '../مسألة.png');
        Storage::disk('local')->assertExists($record['file_path']);
        $this->assertSame('مسألة.png',$record['file_name']);
        $response = $files->download((object)$record);
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff',$response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        foreach (['invalid%', base64_encode('{"kind":"text"}')] as $encoded) {
            try {
                $files->store($encoded,'document');
                $this->fail('Expected file validation to fail.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('file_base64', $e->errors());
            }
        }
    }

    public function test_draft_import_is_scoped_and_never_publishes_existing_homework(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame,'أ'); $b = $this->section($frame,'ب');
        [, $subject] = $this->assign($frame,$a,$employee,'رياضيات');
        $this->assign($frame,$b,$employee,'رياضيات');
        $t = DB::table('users')->where('email',self::TEACHER)->first();
        $source = DB::table('academic_teacher_items')->insertGetId(['section_id'=>$a,'grade_subject_id'=>$subject,'kind'=>'homework','title'=>'مسودة واجب','body'=>'حل مثالين','scheduled_on'=>'2026-12-23','max_score'=>20]);
        $drafts = app(LearningDrafts::class);
        $new = Request::create('/drafts','POST',['kind'=>'homework','source_item_id'=>$source]);
        $this->denial(404,fn()=>$drafts->create($new,$t,$b,$subject));
        $post = $drafts->create($new,$t,$a,$subject);
        $row = $drafts->show($t,$a,$subject,$post)['post'];
        $this->assertSame('draft',$row->state);
        $this->assertSame('حل مثالين',$row->body);
        $this->assertNull($row->published_at);
        $this->assertObjectNotHasProperty('max_score',$row);
        $this->assertObjectNotHasProperty('file_path',$row);
        $this->denial(404,fn()=>$drafts->show($t,$b,$subject,$post));
        try {
            $drafts->create($new,$t,$a,$subject);
            $this->fail('Expected one draft per existing homework source.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_item_id',$e->errors());
        }
        $this->assertDatabaseHas('academic_teacher_items',['id'=>$source,'kind'=>'homework','max_score'=>20]);
        $this->assertDatabaseCount('academic_learning_posts',1);
    }

    private function authFor(string $email): array
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123'])->assertOk()->json('token');
        return ['Authorization' => 'Bearer '.$token];
    }

    private function placed(int $student, int $year, int $section, string $start = '2026-09-01'): array
    {
        $en = DB::table('academic_enrollments')->insertGetId(['student_id' => $student, 'year_id' => $year]);
        $placement = DB::table('academic_placements')->insertGetId(['enrollment_id' => $en, 'section_id' => $section, 'state' => 'current', 'starts_on' => $start]);
        DB::table('academic_current_placements')->insert(['student_id' => $student, 'placement_id' => $placement]);
        return [$en, $placement];
    }

    public function test_classroom_http_flow_direct_publish_private_homework_and_branch_log(): void
    {
        Storage::fake('local');
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ'); $b = $this->section($frame, 'ب');
        [$assignment, $subject] = $this->assign($frame, $a, $employee, 'رياضيات');
        $this->assign($frame, $b, $employee, 'رياضيات');
        $student = (int) DB::table('users')->where('email', 'student@madar.edu')->value('student_id');
        [, $placement] = $this->placed($student, $frame[0], $a);
        $teacher = $this->authFor(self::TEACHER);
        $family = $this->authFor('guardian@madar.edu');
        $learner = $this->authFor('student@madar.edu');
        $supervisor = $this->authFor('supervisor@madar.edu');
        $route = "/api/v1/teacher/sections/$a/subjects/$subject/learning";
        $other = "/api/v1/teacher/sections/$b/subjects/$subject/learning";
        $portal = '/api/v1/portal/learning';
        $log = '/api/v1/academic-learning/log';
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==';
        $this->getJson($route, $teacher)->assertOk()->assertJsonPath('pair.section_id', $a);
        $lesson = $this->postJson($route, ['kind' => 'lesson', 'title' => 'درس الكسور', 'body' => 'قارن البسط والمقام'], $teacher)->assertCreated()->json('post');
        $hw = $this->postJson($route, ['kind' => 'homework', 'title' => 'واجب الكسور', 'body' => 'حل ثلاثة أمثلة.', 'due_on' => '2026-12-22', 'file_base64' => $png, 'file_name' => 'تمرين.png'], $teacher)->assertCreated()->json('post');
        $this->getJson("$portal/$hw", $learner)->assertNotFound();
        $this->getJson("$portal?student=$student", $family)->assertOk()->assertJsonCount(0, 'posts.data');
        $this->getJson($log, $supervisor)->assertOk()->assertJsonCount(0, 'posts.data');
        $this->getJson("$other/$hw", $teacher)->assertNotFound();
        $this->postJson("$route/$hw/publish", ['revision' => 0, 'confirm' => true], $supervisor)->assertForbidden();
        $this->postJson("$route/$hw/publish", ['revision' => 0], $teacher)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->postJson("$route/$hw", ['revision' => 0, 'title' => 'واجب الكسور', 'body' => 'حل أربعة أمثلة.', 'due_on' => '2026-12-22'], $teacher)->assertOk();
        $this->postJson("$route/$hw/publish", ['revision' => 0, 'confirm' => true], $teacher)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson("$route/$hw/publish", ['revision' => 1, 'confirm' => true], $teacher)->assertOk();
        $this->postJson("$route/$lesson/publish", ['revision' => 0, 'confirm' => true], $teacher)->assertOk();
        $this->postJson("$route/$hw/publish", ['revision' => 2, 'confirm' => true], $teacher)->assertConflict();
        $this->postJson("$route/$hw", ['revision' => 2, 'title' => 'عنوان', 'body' => 'تعليمات'], $teacher)->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_learning_published', 'branch_id' => 1]);
        $this->getJson("$log?branch=2", $supervisor)->assertNotFound();
        $this->getJson($log, $teacher)->assertForbidden();
        $this->getJson($log, $supervisor)->assertOk()->assertJsonCount(2, 'posts.data')->assertJsonMissing(['body' => 'حل أربعة أمثلة.']);
        $this->getJson($portal, $learner)->assertOk()->assertJsonCount(2, 'posts.data');
        $this->getJson("$portal/$hw", $learner)->assertOk()->assertJsonPath('post.body', 'حل أربعة أمثلة.')->assertJsonPath('can_submit', true)->assertJsonMissingPath('post.file_path');
        $attachment = $this->get("$portal/$hw/file", $learner)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(base64_decode($png), $attachment->streamedContent());
        $this->getJson("$portal/$hw?student=9999", $family)->assertNotFound();
        $this->getJson("$portal/$hw?student=$student", $family)->assertOk()->assertJsonPath('can_submit', false)->assertJsonMissingPath('post.attachment_name');
        $this->getJson("$portal/$hw/file?student=$student", $family)->assertForbidden();
        $this->postJson("$portal/$hw/submission", ['revision' => 0, 'response' => 'جواب'], $family)->assertForbidden();
        $this->postJson("$portal/$lesson/submission", ['revision' => 0, 'response' => 'جواب'], $learner)->assertNotFound();
        $this->postJson("$portal/$hw/submission", ['revision' => 0], $learner)->assertUnprocessable();
        $receipt = $this->postJson("$portal/$hw/submission", ['revision' => 0, 'response' => 'حلي الخاص', 'file_base64' => $png, 'file_name' => 'تسليم.png'], $learner)->assertCreated()->json('id');
        $this->getJson("$portal/$hw?student=$student", $family)->assertOk()->assertJsonPath('submission', null)->assertJsonPath('post.status', 'submitted')->assertDontSee('حلي الخاص');
        $this->get("$portal/$hw/submission/file", $learner)->assertOk();
        $this->getJson("$route/$hw/submissions", $teacher)->assertOk()->assertJsonPath('submissions.data.0.id', $receipt)->assertJsonMissingPath('submissions.data.0.file_path');
        $this->getJson("$other/$hw/submissions/$receipt/file", $teacher)->assertNotFound();
        $this->postJson("$route/$hw/submissions/$receipt", ['revision' => 0, 'feedback' => 'عمل ممتاز'], $teacher)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson("$route/$hw/submissions/$receipt", ['revision' => 1, 'feedback' => 'عمل ممتاز'], $teacher)->assertOk();
        $this->getJson("$portal/$hw", $learner)->assertOk()->assertJsonPath('submission.feedback', 'عمل ممتاز')->assertJsonPath('can_submit', false);
        $this->getJson("$portal/$hw?student=$student", $family)->assertOk()->assertJsonPath('post.status', 'reviewed')->assertDontSee('عمل ممتاز');
        $this->postJson("$portal/$hw/submission", ['revision' => 2,'response' => 'تعديل'], $learner)->assertConflict();
        $this->assertDatabaseCount('academic_result_assessments', 0);
        $this->assertDatabaseCount('academic_homework_submissions', 1);
        DB::table('academic_placements')->where('id', $placement)->update(['state' => 'ended', 'ends_before' => '2026-12-21']);
        $this->getJson("$portal/$hw", $learner)->assertNotFound();
        $this->getJson("$portal?student=$student", $family)->assertOk()->assertJsonPath('placement', null);
        DB::table('academic_teaching_assignments')->where('id', $assignment)->update(['ends_before' => '2026-12-21']);
        $this->getJson("$route/$hw/submissions", $teacher)->assertNotFound();
    }

    public function test_classroom_web_forms_and_audit_read_only(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        [, $subject] = $this->assign($frame, $a, $employee, 'رياضيات');
        $teacher = DB::table('users')->where('email', self::TEACHER)->value('id');
        $supervisor = DB::table('users')->where('email', 'supervisor@madar.edu')->value('id');
        $route = "/admin/teacher/sections/$a/subjects/$subject/learning";
        $this->withSession(['admin_user_id' => $teacher])->get($route)->assertOk()->assertSee('حفظ مسودة');
        $this->post($route, ['kind' => 'lesson', 'title' => 'درس تجريبي', 'body' => 'شرح التمرين'])->assertRedirect();
        $post = DB::table('academic_learning_posts')->value('id');
        $this->get("$route/$post")->assertOk()->assertSee('انشر للفصل الآن')->assertSee('غير ظاهرة للطلاب');
        $this->post("$route/$post/publish", ['revision' => 0, 'confirm' => '1'])->assertRedirect();
        $this->get("$route/$post")->assertOk()->assertSee('منشور للفصل')->assertDontSee('انشر للفصل الآن');
        $this->withSession(['admin_user_id' => $supervisor])->get('/admin/academic-learning/log')->assertOk()->assertSee('درس تجريبي')->assertSee('عرض فقط')->assertDontSee('شرح التمرين')->assertDontSee('انشر للفصل الآن');
        foreach (['/admin', '/admin/courses'] as $page) {
            $this->get($page)->assertOk()->assertSee('فتح سجل نشر الدروس والواجبات')
                ->assertSee(route('admin.academic-learning.log', ['branch' => 1]));
        }
        $this->get($route)->assertForbidden();
    }

    public function test_school_timezone_deadlines_and_recent_placement_have_distinct_status(): void
    {
        $employee = $this->employee();
        $frame = $this->frame();
        $a = $this->section($frame, 'أ');
        [, $subject] = $this->assign($frame, $a, $employee, 'رياضيات');
        $student = (int) DB::table('users')->where('email', 'student@madar.edu')->value('student_id');
        [, $placement] = $this->placed($student, $frame[0], $a);
        $t = $this->authFor(self::TEACHER);
        $s = $this->authFor('student@madar.edu');
        $route = "/api/v1/teacher/sections/$a/subjects/$subject/learning";
        $hw = $this->postJson($route, ['kind' => 'homework', 'title' => 'واجب اليوم', 'body' => 'التعليمات', 'due_on' => '2026-12-21'], $t)->assertCreated()->json('post');
        $this->postJson("$route/$hw/publish", ['revision' => 0, 'confirm' => true], $t)->assertOk();
        $entry = "/api/v1/portal/learning/$hw";
        $this->getJson($entry, $s)->assertOk()->assertJsonPath('post.status', 'pending');
        $this->travelTo(now('Africa/Khartoum')->setTime(23, 55));
        $this->postJson("$entry/submission", ['revision' => 0, 'response' => 'في الموعد'], $s)->assertCreated();
        $this->getJson($entry, $s)->assertOk()->assertJsonPath('post.submitted_late', false);
        $this->travelTo(now('Africa/Khartoum')->addDay()->setTime(0, 5));
        $this->postJson("$entry/submission", ['revision' => 1, 'response' => 'تم التعديل'], $s)->assertOk();
        $this->getJson($entry, $s)->assertOk()->assertJsonPath('post.submitted_late', true);
        DB::table('academic_homework_submissions')->delete();
        $this->getJson($entry, $s)->assertOk()->assertJsonPath('post.status', 'late_pending');
        DB::table('academic_placements')->where('id', $placement)->update(['starts_on' => '2026-12-22']);
        $this->getJson($entry, $s)->assertOk()->assertJsonPath('post.status', 'reference')->assertJsonPath('can_submit', false);
        $this->postJson("$entry/submission", ['revision' => 0,'response' => 'جواب'], $s)->assertNotFound();
    }

}
