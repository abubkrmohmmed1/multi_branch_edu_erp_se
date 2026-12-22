<?php

namespace Tests\Feature;

use Database\Seeders\InitialErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminWebOrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialErpSeeder::class);
    }

    private function staff(string $name): void
    {
        $this->withSession(['admin_user_id' => DB::table('users')->where('email', $name.'@madar.edu')->value('id'), 'admin_branch_id' => null]);
    }

    public function test_overview_areas_follow_role_and_never_reveal_ungranted_tasks(): void
    {
        $this->staff('admin');
        $this->get('/admin')->assertOk()->assertSeeInOrder(['area=academics', 'area=students', 'area=operations', 'area=oversight'], false);
        $this->staff('supervisor');
        $this->get('/admin')->assertOk()->assertSeeInOrder(['area=academics', 'area=students'], false)->assertDontSee('area=operations', false);
        $this->get('/admin?area=academics')->assertOk()->assertSee('مهام القسم')->assertSeeInOrder(['الجدول والحضور', 'سجل نشر الدروس والواجبات']);
        $this->get('/admin?area=operations')->assertOk()->assertDontSee('مهام القسم')->assertDontSee('إشعارات بنكك المعلقة');
        $this->staff('admissions');
        $this->get('/admin?area=students')->assertOk()->assertSee('التسجيل وأولياء الأمور')->assertDontSee('المالية وبنكك');
        $this->staff('exam_office');
        $this->get('/admin')->assertOk()->assertSeeInOrder(['area=oversight', 'area=students'], false)->assertDontSee('area=academics', false);
        $this->get('/admin?area[]=academics')->assertOk();
    }

    public function test_academic_web_asks_for_an_active_branch_and_explicit_section(): void
    {
        $this->staff('admin');
        DB::table('branches')->where('id', 2)->update(['name' => 'فرع غير نشط للاختبار', 'is_active' => false]);
        $this->get('/admin/academic-enrollment?step=stages')->assertOk()->assertSee('اختار الفرع للقيد والفصول')->assertDontSee('فرع غير نشط للاختبار')->assertDontSee('إضافة صف دراسي');
        $this->get('/admin/academic-enrollment?branch_id=2&step=stages')->assertNotFound();
        $year = DB::table('academic_years')->insertGetId(['name' => '2026-2027']);
        $scope = DB::table('academic_branch_years')->insertGetId(['branch_id' => 1, 'year_id' => $year, 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30', 'state' => 'draft']);
        $grade = DB::table('grade_levels')->insertGetId(['branch_id' => 1, 'name' => 'صف تجريبي جديد', 'stage' => 'عام', 'is_active' => true]);
        $section = DB::table('academic_sections')->insertGetId(['branch_year_id' => $scope, 'grade_id' => $grade, 'name' => 'أ']);
        $this->get('/admin/academic-enrollment?branch_id=1&step=stages')->assertOk()->assertSee('الإعداد الأكاديمي خطوة بخطوة')->assertSessionHas('admin_branch_id', 1);
        $url = '/admin/academic-enrollment?tab=teaching&step=assignments&year='.$scope;
        $this->get($url)->assertOk()->assertSee('اختار الفصل أول')->assertDontSee('id="academic-teaching"', false);
        $this->get($url.'&section='.$section)->assertOk()->assertSee('id="academic-teaching"', false)->assertSee('صف تجريبي جديد');
        $this->get($url.'&section=99999')->assertNotFound();
        $this->staff('supervisor');
        $this->get('/admin/academic-enrollment?branch_id=2&tab=teaching')->assertForbidden();
        $this->get('/admin/academic-enrollment?tab=teaching')->assertOk()->assertSee('اختار الفصل أول')->assertDontSee('اختار الفرع للقيد والفصول');
    }
}
