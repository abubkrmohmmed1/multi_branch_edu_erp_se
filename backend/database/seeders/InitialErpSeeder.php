<?php

namespace Database\Seeders;

use App\Services\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class InitialErpSeeder extends Seeder
{
    public function run(): void
    {
        PermissionCatalog::ensureDefaultsSeeded();
        PermissionCatalog::clearCache();

        $branches = [
            ['name' => 'فرع الخرطوم الرئيسي', 'code' => 'KRT-01', 'city' => 'الخرطوم', 'country' => 'Sudan', 'currency_code' => 'SDG'],
            ['name' => 'فرع أم درمان', 'code' => 'OMD-02', 'city' => 'أم درمان', 'country' => 'Sudan', 'currency_code' => 'SDG'],
            ['name' => 'فرع القاهرة', 'code' => 'CAI-03', 'city' => 'القاهرة', 'country' => 'Egypt', 'currency_code' => 'EGP'],
            ['name' => 'فرع الرياض', 'code' => 'RUH-04', 'city' => 'الرياض', 'country' => 'Saudi Arabia', 'currency_code' => 'SAR'],
        ];

        foreach ($branches as $branch) {
            DB::table('branches')->updateOrInsert(
                ['code' => $branch['code']],
                [...$branch, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $firstBranchId = DB::table('branches')->where('code', 'KRT-01')->value('id');
        $secondBranchId = DB::table('branches')->where('code', 'OMD-02')->value('id');

        DB::table('guardians')->updateOrInsert(
            ['national_id' => '11985001234'],
            [
                'full_name' => 'خالد المنصور عبد الله',
                'phone' => '+249912345678',
                'relationship_type' => 'father',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $guardianId = DB::table('guardians')->where('national_id', '11985001234')->value('id');
        \App\Services\Admissions\GuardianDirectory::indexRecord(DB::table('guardians')->find($guardianId));

        DB::table('students')->updateOrInsert(
            ['academic_code' => 'STU-26-1001'],
            [
                'branch_id' => $firstBranchId,
                'guardian_id' => $guardianId,
                'full_name' => 'ياسمين خالد المنصور عبد الله',
                'father_name_extracted' => 'خالد المنصور عبد الله',
                'grade_level' => 'الثالث الثانوي',
                'sibling_match_status' => 'new_guardian',
                'sibling_discount_percent' => 0,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $studentId = DB::table('students')->where('academic_code', 'STU-26-1001')->value('id');
        DB::table('student_guardian_links')->insertOrIgnore(['student_id' => $studentId, 'guardian_id' => $guardianId, 'relationship' => 'legacy', 'verified' => false]);

        $users = [
            ['email' => 'admin@madar.edu', 'name' => 'د. عبد الرحمن المنصور', 'branch_id' => null, 'guardian_id' => null, 'student_id' => null, 'role' => 'super_admin'],
            ['email' => 'khartoum@madar.edu', 'name' => 'أ. طارق سعيد الزهراني', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'branch_director'],
            ['email' => 'vice@madar.edu', 'name' => 'أ. معتز صلاح الدين', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'vice_principal'],
            ['email' => 'finance@madar.edu', 'name' => 'أ. هيثم بابكر', 'branch_id' => null, 'guardian_id' => null, 'student_id' => null, 'role' => 'finance_manager'],
            ['email' => 'accountant@madar.edu', 'name' => 'أ. محمد الحسن', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'accountant'],
            ['email' => 'supervisor@madar.edu', 'name' => 'د. سلمى عثمان', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'academic_supervisor'],
            ['email' => 'hr@madar.edu', 'name' => 'أ. ريم عبد الله', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'hr_officer'],
            ['email' => 'admissions@madar.edu', 'name' => 'أ. أسماء الطيب', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'admissions'],
            ['email' => 'teacher@madar.edu', 'name' => 'أ. ندى إبراهيم العلي', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'teacher'],
            ['email' => 'exam_office@madar.edu', 'name' => 'أ. طلال مكتب الامتحانات', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => null, 'role' => 'exam_office'],
            ['email' => 'guardian@madar.edu', 'name' => 'خالد المنصور عبد الله', 'branch_id' => $firstBranchId, 'guardian_id' => $guardianId, 'student_id' => null, 'role' => 'guardian'],
            ['email' => 'student@madar.edu', 'name' => 'ياسمين خالد المنصور', 'branch_id' => $firstBranchId, 'guardian_id' => null, 'student_id' => $studentId, 'role' => 'student'],
        ];

        foreach ($users as $u) {
            DB::table('users')->updateOrInsert(
                ['email' => $u['email']],
                [...$u, 'password' => Hash::make('password123'), 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $fees = [
            [
                'branch_id' => $firstBranchId,
                'grade_level' => 'الثالث الثانوي',
                'academic_year' => '2026-2027',
                'tuition_amount' => 1250000,
                'transport_fee' => 180000,
                'sibling_discount_percent' => 15.00,
                'currency_code' => 'SDG',
            ],
            [
                'branch_id' => $secondBranchId,
                'grade_level' => 'الأول المتوسط',
                'academic_year' => '2026-2027',
                'tuition_amount' => 950000,
                'transport_fee' => 150000,
                'sibling_discount_percent' => 15.00,
                'currency_code' => 'SDG',
            ],
        ];

        foreach ($fees as $fee) {
            DB::table('fee_structures')->updateOrInsert(
                ['branch_id' => $fee['branch_id'], 'grade_level' => $fee['grade_level'], 'academic_year' => $fee['academic_year']],
                [...$fee, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        DB::table('courses')->updateOrInsert(
            ['branch_id' => $firstBranchId, 'grade_level' => 'الثالث الثانوي', 'subject_name' => 'الرياضيات المتقدمة'],
            [
                'teacher_name' => 'أ. ندى إبراهيم العلي',
                'description' => 'التفاضل والتكامل والاحتمالات للشهادة الثانوية',
                'color_token' => 'academic',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        $mathCourseId = DB::table('courses')
            ->where('branch_id', $firstBranchId)
            ->where('subject_name', 'الرياضيات المتقدمة')
            ->value('id');

        DB::table('lessons')->updateOrInsert(
            ['course_id' => $mathCourseId, 'lesson_order' => 1],
            [
                'unit_name' => 'الوحدة الأولى: النهايات والاتصال',
                'title' => 'مفهوم النهايات وحسابها جبرياً',
                'content_summary' => 'شرح قواعد النهايات والأمثلة التطبيقية',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        app(\App\Services\StaffRoles::class)->syncFromPrimaryRole(true);
    }
}
