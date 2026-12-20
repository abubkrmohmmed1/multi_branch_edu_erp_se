<?php

namespace Tests\Feature;

use App\Services\Admissions\GuardianDirectory;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuardianRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'email' => "$role@madar.edu", 'password' => 'password123',
        ])->assertOk()->json('token'));
    }

    private function admission(array $parents, int $branch = 1, string $student = 'طالب جديد للاختبار'): array
    {
        return ['full_name' => $student, 'grade_level' => 'الثالث الثانوي', 'branch_id' => $branch,
            'request_key' => (string) Str::uuid(), 'parents' => $parents];
    }

    private function findGuardian(string $kind, string $query, int $branch = 1)
    {
        return $this->postJson('/api/v1/admissions/guardian-search', ['branch_id' => $branch, 'kind' => $kind, 'query' => $query]);
    }

    public function test_admission_grades_are_branch_scoped_and_return_only_active_names(): void
    {
        $this->seed(InitialErpSeeder::class);
        DB::table('grade_levels')->insert([
            ['branch_id' => 1, 'name' => 'صف اختبار نشط', 'stage' => 'اختبار', 'sort_order' => 0, 'is_active' => true],
            ['branch_id' => 1, 'name' => 'صف اختبار موقوف', 'stage' => 'اختبار', 'sort_order' => 1, 'is_active' => false],
            ['branch_id' => 2, 'name' => 'صف اختبار في فرع آخر', 'stage' => 'اختبار', 'sort_order' => 0, 'is_active' => true],
        ]);
        $this->login('admissions');
        $response = $this->getJson('/api/v1/admissions/grades?branch_id=1')->assertOk();
        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertContains('صف اختبار نشط', $response->json('data'));
        $this->assertNotContains('صف اختبار موقوف', $response->json('data'));
        $this->assertNotContains('صف اختبار في فرع آخر', $response->json('data'));
        $this->getJson('/api/v1/admissions/grades?branch_id=2')->assertForbidden();
        $this->login('teacher');
        $this->getJson('/api/v1/admissions/grades?branch_id=1')->assertForbidden();
        $this->login('admin');
        $this->getJson('/api/v1/admissions/grades?branch_id=2')->assertOk()->assertJsonFragment(['صف اختبار في فرع آخر']);
    }

    public function test_masked_cross_branch_lookup_fuzzy_ids_phone_correction_and_replays(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('admin');
        $input = $this->admission([
            'father' => ['mode' => 'new', 'name' => 'أحمد علي محمد الهادي', 'national_id' => '22012345678', 'phone' => '0123456', 'email' => 'parent@example.test'],
            'mother' => ['mode' => 'new', 'name' => 'هند إبراهيم المقصورة', 'national_id' => '22012345679'],
        ]);
        $one = $this->postJson('/api/v1/students', $input)->assertCreated()->assertJsonPath('has_siblings', false)->json('student_id');
        $this->postJson('/api/v1/students', $input)->assertOk()->assertJsonPath('student_id', $one)->assertJsonPath('created', false);
        $this->postJson('/api/v1/students', array_replace($input, ['full_name'=>'شخص مختلف تماماً']))->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->assertDatabaseCount('guardians', 3);
        $this->assertDatabaseHas('students', ['id' => $one, 'guardian_id' => null, 'sibling_discount_percent' => 0]);
        $this->assertDatabaseMissing('users', ['email' => 'parent@example.test']);
        $this->postJson("/api/v1/students/$one/portal-accounts", ['reset_passwords'=>false])->assertOk()->assertJsonPath('portal_accounts.guardian', null)
            ->assertJsonPath('portal_accounts.student.existing', false);
        $this->assertDatabaseHas('users', ['student_id' => $one, 'role' => 'student', 'guardian_id' => null]);
        $this->findGuardian('name', 'احمدعلى محمد الهادي', 2)->assertOk()->assertJsonPath('data.0.reason', 'similar_name');
        $this->findGuardian('name', 'احمد علي محمد الهادي زايد', 2)->assertOk()->assertJsonPath('data.0.reason', 'similar_name');
        $this->findGuardian('phone', '+249123456789', 2)->assertOk()->assertJsonPath('data.0.reason', 'partial_phone');
        $found = $this->findGuardian('identity', '٢٢٠ ١٢٣٤٥٦٧٨', 2)->assertOk()->assertJsonPath('data.0.reason', 'identity');
        $found->assertJsonMissingPath('data.0.national_id')->assertJsonMissingPath('data.0.phone')->assertJsonMissingPath('data.0.guardian_id')->assertJsonPath('data.0.identity_end', '678');
        $token = $found->json('data.0.token');
        $this->findGuardian('email', 'parent@example.test', 2)->assertOk()->assertJsonPath('data.0.reason', 'email');
        $this->postJson('/api/v1/admissions/sibling-preview', ['branch_id' => 2, 'relationship' => 'father', 'token' => $token])
            ->assertExactJson(['has_siblings' => true]);
        $attempt = $this->admission(['father' => ['mode' => 'existing', 'token' => $token, 'complete_phone' => true, 'phone' => '+249123456789'],
            'mother' => ['mode' => 'unavailable', 'reason_choice' => 'other', 'reason' => 'لا تتوفر البيانات وقت التسجيل']], 2);
        $two = $this->postJson('/api/v1/students', $attempt)->assertCreated()->assertJsonPath('has_siblings', true)->json('student_id');
        $this->travel(25)->minutes();
        $this->postJson('/api/v1/students', $attempt)->assertOk()->assertJsonPath('student_id', $two);
        $this->assertDatabaseHas('guardians', ['national_id' => '22012345678', 'phone' => '+249123456789']);
        $this->assertDatabaseHas('student_parent_exceptions', ['student_id' => $two, 'relationship' => 'mother', 'reason_code' => 'other', 'reason' => 'لا تتوفر البيانات وقت التسجيل']);
        $this->assertDatabaseCount('guardians', 3);
        $this->findGuardian('phone', '0123456789', 2)->assertOk()->assertJsonPath('data.0.reason', 'phone');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'post_admissions_guardian_search']);
    }

    public function test_exact_save_recheck_and_scope_no_automatic_link_or_ambiguous_mutation(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('admissions');
        $this->findGuardian('name', 'خالد', 2)->assertForbidden();
        $this->findGuardian('name', 'خال')->assertOk()->assertJsonPath('data.0.name', 'خالد المنصور عبد الله');
        $this->postJson('/api/v1/students', $this->admission([
            'father' => ['mode' => 'new', 'name' => 'خالد نسخ محتمل', 'national_id' => '١١٩٨٥٠٠١٢٣٤'],
            'mother' => ['mode' => 'unavailable', 'reason_choice' => 'other', 'reason' => 'غير متوفرة'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('guardian_details');
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('guardians', 1);
        $token = $this->findGuardian('identity', '11985001234')->json('data.0.token');
        $this->postJson('/api/v1/admissions/sibling-preview', ['branch_id' => 1, 'relationship' => 'father', 'token' => $token])->assertExactJson(['has_siblings' => false]);
        $this->postJson('/api/v1/students', $this->admission([
            'father' => ['mode' => 'existing', 'token' => $token, 'complete_phone' => true, 'phone' => '+249111111111'],
            'mother' => ['mode' => 'unavailable', 'reason_choice' => 'other', 'reason' => 'غير متوفرة'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('guardian_details');
        $this->assertDatabaseHas('guardians', ['national_id' => '11985001234', 'phone' => '+249912345678']);
        $this->login('teacher');
        $this->findGuardian('name', 'خالد')->assertForbidden();
        $this->login('admin');
        $this->postJson('/api/v1/admissions/sibling-preview', ['branch_id' => 1, 'relationship' => 'father', 'token' => $token])->assertUnprocessable();
    }

    public function test_missing_parent_choices_are_validated_and_only_other_accepts_text(): void
    {
        $this->seed(InitialErpSeeder::class);
        $this->login('admin');
        $father = ['mode' => 'new', 'name' => 'ولي طالب تجريبي'];
        $this->postJson('/api/v1/students', $this->admission(['father'=>$father,'mother'=>['mode'=>'unavailable']]))
            ->assertUnprocessable()->assertJsonValidationErrors('parents.mother.reason_choice');
        $this->postJson('/api/v1/students', $this->admission(['father'=>$father,'mother'=>['mode'=>'unavailable','reason_choice'=>'unlisted']]))
            ->assertUnprocessable()->assertJsonValidationErrors('parents.mother.reason_choice');
        $this->postJson('/api/v1/students', $this->admission(['father'=>$father,'mother'=>['mode'=>'unavailable','reason_choice'=>'other']]))
            ->assertUnprocessable()->assertJsonValidationErrors('parents.mother.reason');
        $this->postJson('/api/v1/students', $this->admission(['father'=>['mode'=>'unavailable','reason_choice'=>'deceased'],'mother'=>['mode'=>'unavailable','reason_choice'=>'separated']]))
            ->assertUnprocessable()->assertJsonValidationErrors('parents');
        foreach (['deceased'=>'متوفي','separated'=>'منفصلين'] as $choice => $label) {
            $student = $this->postJson('/api/v1/students', $this->admission(['father'=>$father,'mother'=>['mode'=>'unavailable','reason_choice'=>$choice,'reason'=>'لا يُخزن هذا النص']]))
                ->assertCreated()->json('student_id');
            $this->assertDatabaseHas('student_parent_exceptions',['student_id'=>$student,'relationship'=>'mother','reason_code'=>$choice,'reason'=>$label]);
        }
    }

    public function test_manual_discounts_replace_one_choice_and_staff_note_never_enters_portal(): void
    {
        $this->seed(InitialErpSeeder::class);
        DB::table('student_guardian_links')->where('student_id',1)->update(['verified' => true, 'relationship' => 'mother']);
        DB::table('grade_levels')->insert(['branch_id' => 2, 'name' => 'الأول المتوسط', 'stage' => 'المتوسطة', 'sort_order' => 1, 'is_active' => true]);
        $other = DB::table('students')->insertGetId(['branch_id' => 2,'academic_code'=>'STU-FIXTURE-2','grade_level'=>'الأول المتوسط','full_name'=>'طالبة تجريبية أخرى']);
        DB::table('student_guardian_links')->insert(['student_id'=>$other,'guardian_id'=>1,'relationship'=>'mother','verified'=>true]);
        DB::table('students')->where('id',1)->update(['sibling_discount_percent'=>15]);
        DB::table('fee_structures')->where(['branch_id'=>1,'grade_level'=>'الثالث الثانوي'])->update(['tuition_amount'=>100,'transport_fee'=>20]);
        DB::table('branches')->where('id',1)->update(['invoice_tax_enabled'=>true,'invoice_tax_percent'=>10]);
        $this->login('accountant');
        $id = $this->postJson('/api/v1/invoices',['student_id'=>1,'draft'=>true,'include_transport'=>true])->assertCreated()
            ->assertJsonPath('discount_amount',0)->assertJsonPath('net_amount',132)->assertJsonPath('staff_sibling_stages','["المتوسطة"]')->json('id');
        $this->assertDatabaseCount('account_moves',0);
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'fixed','discount_value'=>'101','discount_reason'=>'Test'])->assertUnprocessable();
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'percent','discount_value'=>'10','discount_reason'=>'Test'])->assertOk()
            ->assertJsonPath('discount_amount',10)->assertJsonPath('invoice_tax_amount',11)->assertJsonPath('net_amount',121);
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'fixed','discount_value'=>'7.50','discount_reason'=>'Test'])->assertOk()
            ->assertJsonPath('discount_amount',7.5)->assertJsonPath('invoice_tax_amount',11.25)->assertJsonPath('net_amount',123.75);
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'none'])->assertOk()->assertJsonPath('net_amount',132);
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'fixed','discount_value'=>'7.50','discount_reason'=>'Test'])->assertOk();
        $this->postJson("/api/v1/invoices/$id/post-draft")->assertOk()->assertJsonPath('state','posted')->assertJsonPath('discount_amount',7.5);
        $this->putJson("/api/v1/invoices/$id/draft-discount", ['discount_type'=>'none'])->assertConflict();
        $this->assertDatabaseCount('account_moves',1);
        $this->login('guardian');
        $this->getJson('/api/v1/portal/overview')->assertOk()->assertJsonPath('invoices.0.id',$id)
            ->assertJsonMissingPath('invoices.0.staff_sibling_stages')->assertJsonMissingPath('invoices.0.manual_discount_reason');
    }
}
