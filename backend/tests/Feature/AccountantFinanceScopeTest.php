<?php

namespace Tests\Feature;

use App\Services\StaffRoles;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * نطاق المحاسب المالي: الفرع بالكامل، أو مرحلة، أو صفوف محددة.
 * الفواتير والإشعارات برّا النطاق ما بتظهرش وما بتتفتحش.
 */
final class AccountantFinanceScopeTest extends TestCase
{
    use RefreshDatabase;

    private int $branch = 1;
    private int $primaryStage = 0;
    private int $middleStage = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialErpSeeder::class);

        DB::table('branches')->insertOrIgnore([
            'id' => $this->branch, 'code' => 'B1', 'name' => 'فرع النطاق', 'city' => 'الخرطوم',
            'is_active' => true, 'currency_code' => 'SDG', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->primaryStage = (int) DB::table('academic_stages')->insertGetId(['name' => 'مرحلة الأساس']);
        $this->middleStage = (int) DB::table('academic_stages')->insertGetId(['name' => 'المرحلة المتوسطة']);
        foreach ([['الصف الأول', $this->primaryStage], ['الصف الرابع', $this->middleStage]] as [$name, $stage]) {
            DB::table('grade_levels')->insert([
                'branch_id' => $this->branch, 'name' => $name, 'stage' => 'عام', 'is_active' => true,
                'academic_stage_id' => $stage, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function student(string $name, string $grade, string $code): int
    {
        return (int) DB::table('students')->insertGetId([
            'branch_id' => $this->branch, 'academic_code' => $code, 'full_name' => $name,
            'grade_level' => $grade, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function invoice(int $studentId, string $number): int
    {
        return (int) DB::table('invoices')->insertGetId([
            'branch_id' => $this->branch, 'student_id' => $studentId, 'invoice_number' => $number,
            'academic_year' => '2026-2027', 'gross_amount' => 1000, 'discount_amount' => 0,
            'net_amount' => 1000, 'paid_amount' => 0, 'currency_code' => 'SDG', 'status' => 'unpaid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function staff(string $role, string $email): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => $role . ' ' . $email, 'email' => $email, 'password' => Hash::make('password123'),
            'role' => $role, 'branch_id' => $this->branch, 'auth_version' => 1,
            'must_change_password' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function scopedAccountant(): int
    {
        $accountant = $this->staff('accountant', 'scope-accountant@madar.edu');
        $actor = DB::table('users')->where('id', $this->staff('super_admin', 'scope-admin@madar.edu'))->first();
        app(StaffRoles::class)->assign(request(), $actor, $accountant, $this->branch, 'accountant', 'stage', [$this->primaryStage]);

        return $accountant;
    }

    public function test_stage_scoped_accountant_only_sees_and_opens_invoices_for_his_grades(): void
    {
        $first = $this->student('طالب الأساس', 'الصف الأول', 'STU-SCOPE-1');
        $fourth = $this->student('طالب المتوسطة', 'الصف الرابع', 'STU-SCOPE-4');
        $this->invoice($first, 'INV-SCOPE-INSIDE');
        $outOfScope = $this->invoice($fourth, 'INV-SCOPE-OUTSIDE');

        $this->withSession(['admin_user_id' => $this->scopedAccountant()]);

        $this->get('/admin/finance/invoices')->assertOk()
            ->assertSee('INV-SCOPE-INSIDE')
            ->assertDontSee('INV-SCOPE-OUTSIDE');

        $this->get('/admin/finance')->assertOk()
            ->assertSee('INV-SCOPE-INSIDE')
            ->assertSee('نطاق عملك المالي');

        // فاتورة برّا الصفوف الموكلة ما بتتفتحش، وما بتكشف وجودها.
        $this->get('/admin/finance/invoices/' . $outOfScope)->assertNotFound();
        $inside = (int) DB::table('invoices')->where('invoice_number', 'INV-SCOPE-INSIDE')->value('id');
        $this->get('/admin/finance/invoices/' . $inside)->assertOk();
    }

    public function test_branch_wide_accountant_still_sees_every_grade_in_the_branch(): void
    {
        $first = $this->student('طالب الأساس', 'الصف الأول', 'STU-SCOPE-11');
        $fourth = $this->student('طالب المتوسطة', 'الصف الرابع', 'STU-SCOPE-14');
        $this->invoice($first, 'INV-SCOPE-ALL-1');
        $this->invoice($fourth, 'INV-SCOPE-ALL-4');

        $accountant = $this->staff('accountant', 'branch-accountant@madar.edu');
        app(StaffRoles::class)->syncFromPrimaryRole(true);
        $this->withSession(['admin_user_id' => $accountant]);

        $this->get('/admin/finance/invoices')->assertOk()
            ->assertSee('INV-SCOPE-ALL-1')
            ->assertSee('INV-SCOPE-ALL-4');
    }

    public function test_switching_to_a_held_accountant_assignment_opens_finance_within_scope(): void
    {
        $first = $this->student('طالب الأساس', 'الصف الأول', 'STU-SCOPE-21');
        $fourth = $this->student('طالب المتوسطة', 'الصف الرابع', 'STU-SCOPE-24');
        $this->invoice($first, 'INV-SWITCH-IN');
        $outOfScope = $this->invoice($fourth, 'INV-SWITCH-OUT');

        // موظف أساسه معلم وعنده إسناد محاسب على مرحلة الأساس بس.
        $teacher = $this->staff('teacher', 'switch-finance-teacher@madar.edu');
        $actor = DB::table('users')->where('id', $this->staff('super_admin', 'switch-finance-admin@madar.edu'))->first();
        app(StaffRoles::class)->assign(request(), $actor, $teacher, $this->branch, 'accountant', 'stage', [$this->primaryStage]);

        $this->withSession(['admin_user_id' => $teacher]);

        // بواجهة المعلم المالية مقفولة.
        $this->get('/admin/finance')->assertForbidden();

        // وتبديل لدور ما بيملكه مرفوض، فما في وصول من غير إسناد حقيقي.
        $this->post('/admin/active-role', ['role' => 'finance_manager'])->assertRedirect();
        $this->assertNotSame('finance_manager', session('admin_active_role'));
        $this->get('/admin/finance')->assertForbidden();

        // بعد التبديل للدور المسند بتفتح المالية بنطاق صفوفه.
        $this->post('/admin/active-role', ['role' => 'accountant'])->assertRedirect();
        $this->assertSame('accountant', session('admin_active_role'));
        $this->get('/admin/finance')->assertOk()->assertSee('INV-SWITCH-IN');
        $this->get('/admin/finance/invoices')->assertOk()
            ->assertSee('INV-SWITCH-IN')
            ->assertDontSee('INV-SWITCH-OUT');
        $this->get('/admin/finance/invoices/' . $outOfScope)->assertNotFound();
    }

    public function test_scope_is_ignored_when_the_active_role_is_not_a_finance_role(): void
    {
        $roles = app(StaffRoles::class);
        $accountant = $this->scopedAccountant();
        $user = DB::table('users')->where('id', $accountant)->first();

        $this->assertSame(['الصف الأول'], $roles->gradeNamesForScope($roles->financeScopeFor($user, 'accountant')));
        $this->assertNull($roles->financeScopeFor($user, 'exam_office'), 'الدور غير المالي ما بيتقيدش بنطاق المحاسب');
        $this->assertSame([], $roles->gradeNamesForScope(['type' => 'branch', 'stage_ids' => [], 'grade_ids' => []]));
    }
}
