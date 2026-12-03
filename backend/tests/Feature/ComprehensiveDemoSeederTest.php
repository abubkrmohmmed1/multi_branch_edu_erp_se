<?php

namespace Tests\Feature;

use Database\Seeders\ComprehensiveDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ComprehensiveDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_comprehensive_demo_seeder_populates_rich_data_and_is_idempotent(): void
    {
        $this->seed(ComprehensiveDemoSeeder::class);

        $firstRunBranchCount = DB::table('branches')->count();
        $firstRunGradeCount = DB::table('grade_levels')->count();
        $firstRunCourseCount = DB::table('courses')->count();
        $firstRunStudentCount = DB::table('students')->count();

        // Re-running must be completely idempotent
        $this->seed(ComprehensiveDemoSeeder::class);

        $this->assertSame($firstRunBranchCount, DB::table('branches')->count());
        $this->assertSame($firstRunGradeCount, DB::table('grade_levels')->count());
        $this->assertSame($firstRunCourseCount, DB::table('courses')->count());
        $this->assertSame($firstRunStudentCount, DB::table('students')->count());

        // Branches & Grade Levels
        $this->assertSame(4, DB::table('branches')->count());
        $krtId = DB::table('branches')->where('code', 'KRT-01')->value('id');
        $omdId = DB::table('branches')->where('code', 'OMD-02')->value('id');
        $this->assertSame(13, DB::table('grade_levels')->where('branch_id', $krtId)->count());
        $this->assertSame(13, DB::table('grade_levels')->where('branch_id', $omdId)->count());
        $this->assertGreaterThanOrEqual(12, DB::table('fee_structures')->count());

        // Guardians, Students, Siblings
        $this->assertGreaterThanOrEqual(6, DB::table('guardians')->count());
        $this->assertGreaterThanOrEqual(11, DB::table('students')->count());
        $this->assertGreaterThanOrEqual(5, DB::table('students')->where('sibling_discount_percent', 15.00)->count());

        // HR, Barcode Attendance, Payroll, Inventory, Custody, Transport
        $this->assertGreaterThanOrEqual(11, DB::table('employees')->count());
        foreach (['teacher', 'accountant', 'hr_officer', 'admissions', 'exam_office', 'storekeeper'] as $roleCode) {
            $this->assertTrue(
                DB::table('employees')->where('role_code', $roleCode)->exists(),
                "Expected employee with role_code '{$roleCode}' to be seeded."
            );
        }
        $this->assertGreaterThanOrEqual(22, DB::table('employee_attendances')->where('method', 'barcode')->count());
        $this->assertSame(4, DB::table('payroll_runs')->count());
        $this->assertGreaterThanOrEqual(11, DB::table('payroll_items')->count());
        $this->assertGreaterThanOrEqual(6, DB::table('inventory_items')->count());
        $this->assertGreaterThanOrEqual(4, DB::table('asset_custodies')->count());
        $this->assertGreaterThanOrEqual(5, DB::table('transport_routes')->count());

        // Courses, Lessons, Assignments, Timetables
        $this->assertGreaterThanOrEqual(11, DB::table('courses')->count());
        foreach ([
            'الرياضيات المتقدمة',
            'الفيزياء',
            'الكيمياء',
            'الأحياء',
            'اللغة العربية',
            'اللغة الإنجليزية',
            'الحاسوب',
            'التاريخ',
        ] as $subject) {
            $this->assertTrue(
                DB::table('courses')->where('subject_name', $subject)->exists(),
                "Expected course for subject '{$subject}' to be seeded."
            );
        }
        $this->assertGreaterThanOrEqual(16, DB::table('lessons')->count());
        $this->assertGreaterThanOrEqual(11, DB::table('assignments')->count());
        $this->assertGreaterThanOrEqual(13, DB::table('timetable_slots')->count());

        // Exams, Questions, Grades, Question Bank, Attendance, Behavior
        $this->assertGreaterThanOrEqual(5, DB::table('exams')->count());
        $this->assertGreaterThanOrEqual(4, DB::table('exam_questions')->count());
        $this->assertGreaterThanOrEqual(5, DB::table('exam_grades')->count());
        $this->assertGreaterThanOrEqual(5, DB::table('question_bank')->count());
        $this->assertGreaterThanOrEqual(33, DB::table('attendances')->count());
        $this->assertGreaterThanOrEqual(3, DB::table('behavior_records')->count());

        // Finance & Reconciliation
        $this->assertGreaterThanOrEqual(6, DB::table('invoices')->count());
        $this->assertGreaterThanOrEqual(4, DB::table('payments')->count());
        $this->assertGreaterThanOrEqual(2, DB::table('payment_notices')->count());
        $this->assertGreaterThanOrEqual(2, DB::table('bank_statements')->count());

        // Pre-approved AI Flashcards & Interactive Visual Assets
        $this->assertGreaterThanOrEqual(6, DB::table('flashcards')->where('is_approved', true)->count());
        $visuals = DB::table('lesson_visual_assets')
            ->where('status', 'approved')
            ->where('kind', 'interactive_json')
            ->get();
        $this->assertGreaterThanOrEqual(4, $visuals->count());

        foreach ($visuals as $asset) {
            $payload = json_decode($asset->payload_json, true);
            $this->assertIsArray($payload);
            $this->assertArrayHasKey('scene_type', $payload);
            $this->assertArrayHasKey('title_ar', $payload);
            $this->assertArrayHasKey('summary_ar', $payload);
            $this->assertArrayHasKey('nodes', $payload);
            $this->assertArrayHasKey('edges', $payload);
            $this->assertNotEmpty($payload['nodes']);
        }
    }
}
