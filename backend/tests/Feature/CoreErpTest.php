<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreErpTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('token');
    }

    public function test_super_admin_manages_branches_and_fee_structures(): void
    {
        $this->seed(InitialErpSeeder::class);
        $token = $this->loginAs('admin@madar.edu');

        $branchRes = $this->withToken($token)->postJson('/api/v1/branches', [
            'name' => 'فرع بورتسودان',
            'code' => 'PZU-05',
            'city' => 'بورتسودان',
            'country' => 'Sudan',
            'currency_code' => 'SDG',
        ])->assertStatus(201);

        $this->withToken($token)->postJson('/api/v1/fee-structures', [
            'branch_id' => $branchRes->json('id'),
            'grade_level' => 'السادس الابتدائي',
            'academic_year' => '2026-2027',
            'tuition_amount' => 800000,
            'transport_fee' => 120000,
            'sibling_discount_percent' => 15,
            'currency_code' => 'SDG',
        ])->assertStatus(201);
    }

    public function test_admissions_sibling_matching_and_inter_branch_transfer(): void
    {
        $this->seed(InitialErpSeeder::class);
        $token = $this->loginAs('admin@madar.edu');

        $exact = $this->withToken($token)->postJson('/api/v1/students', [
            'branch_id' => 1,
            'student_national_id' => '12014009911',
            'full_name' => 'أحمد خالد المنصور عبد الله',
            'grade_level' => 'الأول المتوسط',
            'guardian_national_id' => '11985001234',
            'guardian_name' => 'خالد المنصور عبد الله',
        ]);
        $exact->assertStatus(201)
            ->assertJsonPath('sibling_match.status', 'exact_match')
            ->assertJsonPath('sibling_match.discount_percent', 15)
            ->assertJsonPath('portal_accounts.guardian.existing', true)
            ->assertJsonPath('portal_accounts.student.existing', false);

        // Verify newly admitted student can immediately log into the portal with generated credentials
        $studentEmail = $exact->json('portal_accounts.student.email');
        $studentPass = $exact->json('portal_accounts.student.temporary_password');
        $this->postJson('/api/v1/auth/login', [
            'email' => $studentEmail,
            'password' => $studentPass,
        ])->assertStatus(200)->assertJsonPath('user.role', 'student');

        $this->withToken($token)->postJson('/api/v1/students/1/transfer', [
            'target_branch_id' => 2,
        ])->assertStatus(200)->assertJsonPath('to_branch_id', 2);

        $this->assertEquals(2, (int) DB::table('students')->where('id', 1)->value('branch_id'));
    }

    public function test_branch_scoped_staff_only_sees_and_acts_on_own_branch(): void
    {
        $this->seed(InitialErpSeeder::class);
        $adminToken = $this->loginAs('admin@madar.edu');

        $omdStudentId = $this->withToken($adminToken)->postJson('/api/v1/students', [
            'branch_id' => 2,
            'full_name' => 'عمر حسن علي',
            'grade_level' => 'الأول المتوسط',
            'guardian_national_id' => '11980007777',
            'guardian_name' => 'حسن علي أحمد',
        ])->json('student_id');

        $accToken = $this->loginAs('accountant@madar.edu');
        $this->withToken($accToken)->getJson('/api/v1/branches')->assertJsonCount(1, 'data');
        $this->withToken($accToken)->postJson('/api/v1/invoices', ['student_id' => $omdStudentId])
            ->assertStatus(403);
    }
}
