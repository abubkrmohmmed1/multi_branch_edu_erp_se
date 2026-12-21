<?php

namespace Tests\Feature;

use App\Services\Portal\PortalUsername;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentProfilePortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://school.example.test', 'app.key' => 'base64:'.base64_encode(str_repeat('v', 32))]);
        $this->seed(InitialErpSeeder::class);
    }

    private function staff(string $role): self
    {
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', $role.'@madar.edu')->value('id')]);

        return $this;
    }

    private function student(array $overrides = []): int
    {
        return DB::table('students')->insertGetId($overrides + ['branch_id' => 1, 'academic_code' => 'TEST-'.Str::random(10),
            'full_name' => 'مها محمد التجريبية', 'grade_level' => 'الثالث الثانوي', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function parentLink(int $student, int $id, string $recipient = 'father', bool $verified = true): void
    {
        DB::table('student_guardian_links')->insert(['student_id' => $student, 'guardian_id' => $id, 'relationship' => $recipient, 'verified' => $verified]);
    }

    private function guardian(): int
    {
        return DB::table('guardians')->insertGetId(['full_name' => 'آمنة صلاح التجريبية', 'national_id' => Str::upper(Str::random(10)), 'relationship_type' => 'mother']);
    }

    private function action(int $student, string $recipient, ?int $guardian = null, string $action = 'prepare', bool $confirmed = true)
    {
        return $this->postJson("/admin/students/$student/portal/$recipient", ['action' => $action, 'confirmed' => $confirmed, 'guardian_id' => $guardian]);
    }

    private function issue(int $student, string $recipient, ?int $guardian = null): string
    {
        $url = $this->action($student, $recipient, $guardian)->assertOk()->assertHeader('cache-control', 'no-store, private')->json('activation_url');
        $this->assertStringStartsWith('https://school.example.test/portal/activate#', $url);

        return parse_url($url, PHP_URL_FRAGMENT);
    }

    private function activate(string $token, string $password = 'test-form-only123')
    {
        return $this->post('/portal/activate', ['token' => $token, 'password' => $password, 'password_confirmation' => $password]);
    }

    private function login(string $login, string $password = 'password123'): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['email' => $login, 'password' => $password])->assertOk()->json('token'));
    }

    public function test_web_profile_edits_only_basic_identity_and_requires_permission_branch_and_revision(): void
    {
        $student = $this->student();
        $other = $this->student(['branch_id' => 2, 'national_id_lookup' => '77889900', 'student_national_id' => '٧٧٨٨-٩٩٠٠']);
        $url = "/admin/students/$student";
        $this->get($url)->assertRedirect('/admin/login');
        $record = DB::table('students')->find($student);
        $invoiceId = DB::table('invoices')->insertGetId(['branch_id' => 1, 'student_id' => $student, 'invoice_number' => 'TEST-SNAPSHOT',
            'academic_year' => '2026-2027', 'gross_amount' => 800, 'discount_amount' => 0, 'net_amount' => 800, 'paid_amount' => 0,
            'currency_code' => 'SDG', 'status' => 'unpaid', 'state' => 'posted']);
        $invoice = DB::table('invoices')->find($invoiceId);
        $this->staff('accountant')->get($url)->assertOk()->assertDontSee('تعديل البيانات')->assertDontSee('حسابات البوابة');
        $this->postJson($url.'/profile', [])->assertForbidden();
        $this->staff('admissions')->get("/admin/students/$other")->assertForbidden();
        $this->postJson("/admin/students/$other/profile", [])->assertForbidden();
        $this->get('/admin/branches')->assertSee($url)->assertSee('ملف الطالب');
        $this->get($url)->assertSee('تعديل البيانات')->assertSee('حسابات البوابة');
        $this->postJson($url.'/profile', ['full_name' => 'مها صلاح المصححة', 'student_national_id' => '77 88-99 00', 'profile_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('student_national_id');
        $this->post($url.'/profile', ['full_name' => 'مها صلاح المصححة', 'student_national_id' => '٤٥٦-٧٨٩٠', 'profile_version' => 0,
            'academic_code' => 'CANNOT-CHANGE', 'guardian_id' => 1, 'branch_id' => 2, 'grade_level' => 'CANNOT-CHANGE'])
            ->assertRedirect($url);
        $this->assertDatabaseHas('students', ['id' => $student, 'full_name' => 'مها صلاح المصححة', 'student_national_id' => '4567890',
            'branch_id' => 1, 'grade_level' => $record->grade_level, 'guardian_id' => null, 'academic_code' => $record->academic_code, 'profile_version' => 1]);
        $this->assertSame((array) $invoice, (array) DB::table('invoices')->find($invoiceId));
        $this->postJson($url.'/profile', ['full_name' => 'تعديل قديم غير مقبول', 'profile_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('profile_version');
        $audit = DB::table('audit_logs')->where('action', 'student_profile_corrected')->first();
        $this->assertStringNotContainsString('4567890', $audit->payload);
        $this->assertSame(['full_name', 'student_national_id'], json_decode($audit->payload, true)['fields']);
    }

    public function test_web_registration_links_to_profile_but_never_issues_accounts_or_access(): void
    {
        $this->staff('admissions')->post('/admin/admissions', [
            'branch_id' => 1, 'full_name' => 'طالب تجريبي للملف', 'grade_level' => 'الثالث الثانوي', 'request_key' => (string) Str::uuid(),
            'parents' => [
                'father' => ['mode' => 'new', 'name' => 'ولي أمر طالب تجريبي', 'national_id' => '9900055511'],
                'mother' => ['mode' => 'unavailable', 'reason_choice' => 'deceased'],
            ],
        ])->assertRedirect('/admin/admissions')->assertSessionHas('registered_student');
        $student = DB::table('students')->latest('id')->first();
        $this->get('/admin/admissions')->assertOk()->assertSee('/admin/students/'.$student->id)->assertSee('ملف الطالب');
        $this->assertDatabaseMissing('users', ['student_id' => $student->id]);
        $this->assertDatabaseCount('portal_activations', 0);
        $this->assertDatabaseCount('guardian_portal_grants', 0);
    }

    public function test_links_are_one_use_private_passive_on_get_and_never_reset_an_existing_account(): void
    {
        $student = $this->student();
        $mother = $this->guardian();
        $this->parentLink($student, $mother, 'mother');
        $this->staff('admissions');
        $this->action($student, 'mother', $mother, confirmed: false)->assertUnprocessable();
        $this->action($student, 'mother', 1)->assertConflict();
        $old = $this->issue($student, 'mother', $mother);
        $token = $this->issue($student, 'mother', $mother);
        $this->assertDatabaseHas('portal_activations', ['token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('portal_activations', ['token_hash' => $token]);
        $this->assertNotSame($old, $token);
        $this->get('/portal/activate')->assertOk()->assertHeader('referrer-policy', 'no-referrer')->assertDontSee($token);
        $this->assertDatabaseMissing('users', ['guardian_id' => $mother]);
        $this->assertDatabaseMissing('guardian_portal_grants', ['student_id' => $student, 'guardian_id' => $mother]);
        $this->activate($old)->assertUnprocessable();
        $this->activate($token, 'short')->assertUnprocessable();
        $res = $this->activate($token)->assertOk()->assertSee('حسابك اتفعّل');
        $this->assertMatchesRegularExpression('/id="username">amina[0-9]{4}</', $res->getContent());
        preg_match('/id="username">(amina[0-9]{4})</', $res->getContent(), $match);
        $this->activate($token, 'different-password123')->assertUnprocessable();
        $this->login(strtoupper($match[1]), 'test-form-only123');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonPath('students.0.id', $student)->assertJsonCount(1, 'students');
        $this->assertDatabaseMissing('portal_activations', ['token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseHas('guardian_portal_grants', ['student_id' => $student, 'guardian_id' => $mother]);
        $this->assertNotContains($token, DB::table('audit_logs')->pluck('payload')->all());
    }

    public function test_active_grant_is_child_specific_preserves_legacy_and_limits_finance_and_receipts(): void
    {
        Storage::fake('local');
        $a = $this->student(['branch_id' => 2]);
        $b = $this->student(['branch_id' => 2]);
        $guardian = (int) DB::table('users')->where('role', 'guardian')->value('guardian_id');
        $this->parentLink($a, $guardian);
        $this->parentLink($b, $guardian);
        $staff = $this->staff('admin');
        $before = DB::table('users')->where('guardian_id', $guardian)->first();
        $this->login('guardian@madar.edu');
        $this->getJson('/api/v1/portal/overview')->assertJsonCount(1, 'students')->assertJsonPath('students.0.id', 1);
        $staff->action($a, 'father', $guardian)->assertOk()->assertExactJson(['updated' => true]);
        $this->assertSame((array) $before, (array) DB::table('users')->find($before->id));
        $this->assertDatabaseMissing('guardian_portal_grants', ['student_id' => $b]);
        $invoice = fn (int $student) => DB::table('invoices')->insertGetId(['branch_id' => 2, 'student_id' => $student,
            'invoice_number' => 'TEST-INV-'.$student, 'academic_year' => '2026-2027', 'gross_amount' => 1000, 'discount_amount' => 0,
            'net_amount' => 1000, 'paid_amount' => 0, 'currency_code' => 'SDG', 'status' => 'unpaid', 'state' => 'posted']);
        $allowed = $invoice($a);
        $denied = $invoice($b);
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonCount(2, 'students')->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.id', $allowed);
        $notice = $this->postJson('/api/v1/portal/payment-notices', ['invoice_id' => $allowed, 'amount' => 100, 'reference_no' => 'TEST-NOTICE'])->assertCreated()->json('id');
        Storage::disk('local')->put('receipts/test.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+ZkAAAAASUVORK5CYII='));
        DB::table('payment_notices')->where('id', $notice)->update(['receipt_image_path' => 'receipts/test.png']);
        $this->getJson("/api/v1/portal/payment-notices/$notice/receipt")->assertOk();
        $this->postJson('/api/v1/portal/payment-notices', ['invoice_id' => $denied, 'amount' => 100, 'reference_no' => 'TEST-NOTICE2'])->assertForbidden();
        $staff->action($a, 'father', $guardian, 'revoke')->assertOk();
        $this->getJson("/api/v1/portal/payment-notices/$notice/receipt")->assertForbidden();
        $this->getJson('/api/v1/portal/overview')->assertJsonCount(1, 'students')->assertJsonPath('students.0.id', 1)
            ->assertJsonCount(0, 'invoices')->assertJsonCount(0, 'payment_notices');
    }

    public function test_mother_and_father_are_independent_and_pending_links_do_not_replace_an_account(): void
    {
        $child = $this->student();
        $sibling = $this->student();
        $newGuardian = $this->guardian();
        $legacyGuardian = (int) DB::table('users')->where('role', 'guardian')->value('guardian_id');
        $this->parentLink($child, $legacyGuardian);
        $this->parentLink($child, $newGuardian, 'mother');
        $this->parentLink($sibling, $newGuardian, 'mother');
        $this->staff('admin');
        $one = $this->issue($child, 'mother', $newGuardian);
        $two = $this->issue($sibling, 'mother', $newGuardian);
        $this->action($child, 'father', $legacyGuardian)->assertOk()->assertExactJson(['updated' => true]);
        $this->activate($one)->assertOk();
        $before = DB::table('users')->where('guardian_id', $newGuardian)->first();
        $this->activate($two, 'do-not-change123')->assertUnprocessable();
        $this->assertSame((array) $before, (array) DB::table('users')->where('guardian_id', $newGuardian)->first());
        $this->assertDatabaseMissing('guardian_portal_grants', ['student_id' => $sibling]);
        $this->assertDatabaseHas('guardian_portal_grants', ['student_id' => $child, 'guardian_id' => $legacyGuardian]);
        $this->assertDatabaseHas('guardian_portal_grants', ['student_id' => $child, 'guardian_id' => $newGuardian]);
        DB::table('student_guardian_links')->where(['student_id' => $child, 'guardian_id' => $newGuardian])->update(['verified' => false]);
        $this->login($before->email, 'test-form-only123');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonCount(0, 'students');
    }

    public function test_guardian_username_uses_short_transliterated_name_and_tries_another_suffix(): void
    {
        $this->assertSame('ahmed', PortalUsername::guardianStem('أَحْمَد محمد علي'));
        $this->assertSame('abubakr', PortalUsername::guardianStem('أبو بكر خالد'));
        $this->assertSame('salma', PortalUsername::guardianStem('سلمى عمر'));
        $this->assertSame('alvaro', PortalUsername::guardianStem('Àlvaro Lopez'));
        $this->assertSame('wali', PortalUsername::guardianStem('123'));
        DB::table('users')->where('email', 'guardian@madar.edu')->update(['email' => 'ahmed9999'.PortalUsername::LOGIN_SUFFIX]);
        $this->assertSame('ahmed1000', PortalUsername::guardian('أحمد محمد علي', 9999));
        $this->assertSame('ahmed4821', PortalUsername::guardian('أحمد إبراهيم', 4821));
    }

    public function test_student_activation_cancel_expire_and_branch_checks(): void
    {
        $s = $this->student();
        $remote = $this->student(['branch_id' => 2]);
        $mother = $this->guardian();
        $this->parentLink($s, $mother, 'mother', false);
        $this->staff('admissions');
        $this->action($remote, 'student')->assertForbidden();
        $this->action($s, 'mother', $mother)->assertConflict();
        $stale = $this->issue($s, 'student');
        $this->action($s, 'student', action: 'cancel')->assertOk();
        $this->activate($stale)->assertUnprocessable();
        $expiring = $this->issue($s, 'student');
        $this->travel(49)->hours();
        $this->activate($expiring)->assertUnprocessable();
        $token = $this->issue($s, 'student');
        $this->assertMatchesRegularExpression('/id="username">m[0-9]{8}</', $this->activate($token)->assertOk()->getContent());
        $this->assertDatabaseHas('users', ['student_id' => $s, 'guardian_id' => null, 'must_change_password' => false]);
        $this->assertDatabaseCount('guardian_portal_grants', 0);
    }
}
