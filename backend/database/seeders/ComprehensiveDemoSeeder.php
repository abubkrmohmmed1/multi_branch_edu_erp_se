<?php

namespace Database\Seeders;

use App\Http\Controllers\Api\V1\AcademicCatalogController;
use App\Services\Academics\AcademicStages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ComprehensiveDemoSeeder extends Seeder
{
    private const ACADEMIC_YEAR = '2026-2027';

    public function run(): void
    {
        $this->call(InitialErpSeeder::class);

        $branches = DB::table('branches')->get()->keyBy('code');

        $this->seedGradeLevelsAndFees($branches);
        $routesByBranch = $this->seedTransportRoutes($branches);
        $studentsByCode = $this->seedGuardiansAndStudents($branches, $routesByBranch);
        $employeesByCode = $this->seedEmployeesAttendanceAndPayroll($branches);
        $this->seedInventoryAndCustodies($branches, $employeesByCode);
        $coursesByKey = $this->seedCoursesLessonsAndVisuals($branches);
        $this->seedTimetables($branches);
        $this->seedExamsAndQuestionBank($branches, $studentsByCode);
        $this->seedAttendanceAndBehavior($branches, $studentsByCode);
        $this->seedFinanceAndReconciliation($branches, $studentsByCode);
    }

    private function seedGradeLevelsAndFees($branches): void
    {
        $now = now();

        // Seed all 13 standard grades for KRT-01 and OMD-02
        foreach (['KRT-01', 'OMD-02'] as $code) {
            if (!isset($branches[$code])) {
                continue;
            }
            $branchId = $branches[$code]->id;
            foreach (AcademicCatalogController::STANDARD_GRADES as $grade) {
                DB::table('grade_levels')->updateOrInsert(
                    ['branch_id' => $branchId, 'name' => $grade['name']],
                    [
                        'stage' => $grade['stage'],
                        'academic_stage_id' => app(AcademicStages::class)->existingStageId($grade['stage']),
                        'sort_order' => $grade['sort_order'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        // Seed key grades across Primary, Middle, and High for CAI-03 and RUH-04
        $keyGradeNames = [
            'الأول الابتدائي',
            'الثالث الابتدائي',
            'السادس الابتدائي',
            'الأول المتوسط',
            'الثالث المتوسط',
            'الأول الثانوي',
            'الثالث الثانوي',
        ];
        foreach (['CAI-03', 'RUH-04'] as $code) {
            if (!isset($branches[$code])) {
                continue;
            }
            $branchId = $branches[$code]->id;
            foreach (AcademicCatalogController::STANDARD_GRADES as $grade) {
                if (!in_array($grade['name'], $keyGradeNames, true)) {
                    continue;
                }
                DB::table('grade_levels')->updateOrInsert(
                    ['branch_id' => $branchId, 'name' => $grade['name']],
                    [
                        'stage' => $grade['stage'],
                        'academic_stage_id' => app(AcademicStages::class)->existingStageId($grade['stage']),
                        'sort_order' => $grade['sort_order'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        // Fee structures across Primary, Middle, and High School for all 4 branches
        $feeTemplates = [
            'KRT-01' => [
                ['grade_level' => 'الثالث الابتدائي', 'tuition_amount' => 750000, 'transport_fee' => 150000],
                ['grade_level' => 'السادس الابتدائي', 'tuition_amount' => 820000, 'transport_fee' => 150000],
                ['grade_level' => 'الأول المتوسط', 'tuition_amount' => 950000, 'transport_fee' => 165000],
                ['grade_level' => 'الثالث المتوسط', 'tuition_amount' => 1050000, 'transport_fee' => 165000],
                ['grade_level' => 'الأول الثانوي', 'tuition_amount' => 1150000, 'transport_fee' => 180000],
                ['grade_level' => 'الثالث الثانوي', 'tuition_amount' => 1250000, 'transport_fee' => 180000],
            ],
            'OMD-02' => [
                ['grade_level' => 'الرابع الابتدائي', 'tuition_amount' => 720000, 'transport_fee' => 140000],
                ['grade_level' => 'الأول المتوسط', 'tuition_amount' => 950000, 'transport_fee' => 150000],
                ['grade_level' => 'الأول الثانوي', 'tuition_amount' => 1100000, 'transport_fee' => 160000],
            ],
            'CAI-03' => [
                ['grade_level' => 'السادس الابتدائي', 'tuition_amount' => 24000, 'transport_fee' => 4500],
                ['grade_level' => 'الأول المتوسط', 'tuition_amount' => 28000, 'transport_fee' => 4500],
                ['grade_level' => 'الثالث الثانوي', 'tuition_amount' => 36000, 'transport_fee' => 5000],
            ],
            'RUH-04' => [
                ['grade_level' => 'السادس الابتدائي', 'tuition_amount' => 14000, 'transport_fee' => 2500],
                ['grade_level' => 'الثالث المتوسط', 'tuition_amount' => 16500, 'transport_fee' => 2500],
                ['grade_level' => 'الثالث الثانوي', 'tuition_amount' => 19500, 'transport_fee' => 3000],
            ],
        ];

        foreach ($feeTemplates as $branchCode => $items) {
            if (!isset($branches[$branchCode])) {
                continue;
            }
            $branch = $branches[$branchCode];
            foreach ($items as $fee) {
                DB::table('fee_structures')->updateOrInsert(
                    [
                        'branch_id' => $branch->id,
                        'grade_level' => $fee['grade_level'],
                        'academic_year' => self::ACADEMIC_YEAR,
                    ],
                    [
                        'tuition_amount' => $fee['tuition_amount'],
                        'transport_fee' => $fee['transport_fee'],
                        'sibling_discount_percent' => 15.00,
                        'currency_code' => $branch->currency_code,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }
    }

    private function seedTransportRoutes($branches): array
    {
        $now = now();
        $routes = [
            ['branch' => 'KRT-01', 'route_name' => 'خط الرياض - العمارات', 'driver_name' => 'أحمد دفع الله', 'driver_phone' => '+249911223344', 'vehicle_plate' => 'خ ر 4512', 'monthly_fee' => 180000, 'capacity' => 28],
            ['branch' => 'KRT-01', 'route_name' => 'خط بحري - كافوري', 'driver_name' => 'مبارك التوم', 'driver_phone' => '+249922334455', 'vehicle_plate' => 'خ ر 7820', 'monthly_fee' => 180000, 'capacity' => 30],
            ['branch' => 'OMD-02', 'route_name' => 'خط المهندسين - الثورة', 'driver_name' => 'السر بابكر', 'driver_phone' => '+249933445566', 'vehicle_plate' => 'أ م 3319', 'monthly_fee' => 150000, 'capacity' => 26],
            ['branch' => 'CAI-03', 'route_name' => 'خط مدينة نصر - التجمع', 'driver_name' => 'سامح عبد العزيز', 'driver_phone' => '+201011223344', 'vehicle_plate' => 'ق هـ ج 842', 'monthly_fee' => 4500, 'capacity' => 24],
            ['branch' => 'RUH-04', 'route_name' => 'خط العليا - النرجس', 'driver_name' => 'سعد القحطاني', 'driver_phone' => '+966501122334', 'vehicle_plate' => 'أ ب د 5521', 'monthly_fee' => 2500, 'capacity' => 28],
        ];

        $map = [];
        foreach ($routes as $r) {
            if (!isset($branches[$r['branch']])) {
                continue;
            }
            $branch = $branches[$r['branch']];
            DB::table('transport_routes')->updateOrInsert(
                ['branch_id' => $branch->id, 'route_name' => $r['route_name']],
                [
                    'driver_name' => $r['driver_name'],
                    'driver_phone' => $r['driver_phone'],
                    'vehicle_plate' => $r['vehicle_plate'],
                    'monthly_fee' => $r['monthly_fee'],
                    'currency_code' => $branch->currency_code,
                    'capacity' => $r['capacity'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $id = DB::table('transport_routes')
                ->where('branch_id', $branch->id)
                ->where('route_name', $r['route_name'])
                ->value('id');
            $map[$r['branch']][] = $id;
        }

        return $map;
    }

    private function seedGuardiansAndStudents($branches, array $routesByBranch): array
    {
        $now = now();
        $passwordHash = Hash::make('password123');

        $guardians = [
            ['national_id' => '11985001234', 'full_name' => 'خالد المنصور عبد الله', 'phone' => '+249912345678', 'relationship_type' => 'father', 'branch' => 'KRT-01', 'email' => 'guardian@madar.edu'],
            ['national_id' => '11986002345', 'full_name' => 'أحمد الطيب محمد', 'phone' => '+249915556677', 'relationship_type' => 'father', 'branch' => 'KRT-01', 'email' => 'guardian2@madar.edu'],
            ['national_id' => '11987003456', 'full_name' => 'منى عبد الرحمن حسن', 'phone' => '+249918889900', 'relationship_type' => 'mother', 'branch' => 'KRT-01', 'email' => 'guardian3@madar.edu'],
            ['national_id' => '11988004567', 'full_name' => 'عثمان بابكر علي', 'phone' => '+249912223311', 'relationship_type' => 'father', 'branch' => 'OMD-02', 'email' => 'guardian4@madar.edu'],
            ['national_id' => '29001011234567', 'full_name' => 'محمود حسن إبراهيم', 'phone' => '+201022334455', 'relationship_type' => 'father', 'branch' => 'CAI-03', 'email' => 'guardian5@madar.edu'],
            ['national_id' => '1088776655', 'full_name' => 'فهد عبد العزيز الدوسري', 'phone' => '+966551234567', 'relationship_type' => 'father', 'branch' => 'RUH-04', 'email' => 'guardian6@madar.edu'],
        ];

        $guardianIds = [];
        foreach ($guardians as $g) {
            DB::table('guardians')->updateOrInsert(
                ['national_id' => $g['national_id']],
                [
                    'full_name' => $g['full_name'],
                    'phone' => $g['phone'],
                    'relationship_type' => $g['relationship_type'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $gId = DB::table('guardians')->where('national_id', $g['national_id'])->value('id');
            \App\Services\Admissions\GuardianDirectory::indexRecord(DB::table('guardians')->find($gId));
            $guardianIds[$g['national_id']] = $gId;

            $branchId = $branches[$g['branch']]->id ?? null;
            DB::table('users')->updateOrInsert(
                ['email' => $g['email']],
                [
                    'name' => $g['full_name'],
                    'branch_id' => $branchId,
                    'guardian_id' => $gId,
                    'student_id' => null,
                    'role' => 'guardian',
                    'password' => $passwordHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        $students = [
            // Branch 1: KRT-01 (includes InitialErpSeeder's STU-26-1001 + sibling STU-26-1002)
            ['academic_code' => 'STU-26-1001', 'branch' => 'KRT-01', 'guardian_nid' => '11985001234', 'full_name' => 'ياسمين خالد المنصور عبد الله', 'father_name' => 'خالد المنصور عبد الله', 'grade_level' => 'الثالث الثانوي', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student@madar.edu'],
            ['academic_code' => 'STU-26-1002', 'branch' => 'KRT-01', 'guardian_nid' => '11985001234', 'full_name' => 'عمر خالد المنصور عبد الله', 'father_name' => 'خالد المنصور عبد الله', 'grade_level' => 'الثالث المتوسط', 'sibling_match_status' => 'exact_match', 'discount' => 15.00, 'email' => 'student2@madar.edu'],
            ['academic_code' => 'STU-26-1003', 'branch' => 'KRT-01', 'guardian_nid' => '11986002345', 'full_name' => 'سارة أحمد الطيب محمد', 'father_name' => 'أحمد الطيب محمد', 'grade_level' => 'السادس الابتدائي', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student3@madar.edu'],
            ['academic_code' => 'STU-26-1004', 'branch' => 'KRT-01', 'guardian_nid' => '11986002345', 'full_name' => 'يوسف أحمد الطيب محمد', 'father_name' => 'أحمد الطيب محمد', 'grade_level' => 'الثالث الابتدائي', 'sibling_match_status' => 'exact_match', 'discount' => 15.00, 'email' => 'student4@madar.edu'],
            ['academic_code' => 'STU-26-1005', 'branch' => 'KRT-01', 'guardian_nid' => '11987003456', 'full_name' => 'ليان عبد الله حسن', 'father_name' => 'عبد الله حسن', 'grade_level' => 'الأول الثانوي', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student5@madar.edu'],
            // Branch 2: OMD-02
            ['academic_code' => 'STU-26-2001', 'branch' => 'OMD-02', 'guardian_nid' => '11988004567', 'full_name' => 'مازن عثمان بابكر علي', 'father_name' => 'عثمان بابكر علي', 'grade_level' => 'الأول المتوسط', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student6@madar.edu'],
            ['academic_code' => 'STU-26-2002', 'branch' => 'OMD-02', 'guardian_nid' => '11988004567', 'full_name' => 'رغد عثمان بابكر علي', 'father_name' => 'عثمان بابكر علي', 'grade_level' => 'الرابع الابتدائي', 'sibling_match_status' => 'exact_match', 'discount' => 15.00, 'email' => 'student7@madar.edu'],
            // Branch 3: CAI-03
            ['academic_code' => 'STU-26-3001', 'branch' => 'CAI-03', 'guardian_nid' => '29001011234567', 'full_name' => 'آدم محمود حسن إبراهيم', 'father_name' => 'محمود حسن إبراهيم', 'grade_level' => 'الثالث الثانوي', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student8@madar.edu'],
            ['academic_code' => 'STU-26-3002', 'branch' => 'CAI-03', 'guardian_nid' => '29001011234567', 'full_name' => 'مريم محمود حسن إبراهيم', 'father_name' => 'محمود حسن إبراهيم', 'grade_level' => 'الأول المتوسط', 'sibling_match_status' => 'exact_match', 'discount' => 15.00, 'email' => 'student9@madar.edu'],
            // Branch 4: RUH-04
            ['academic_code' => 'STU-26-4001', 'branch' => 'RUH-04', 'guardian_nid' => '1088776655', 'full_name' => 'فيصل فهد عبد العزيز الدوسري', 'father_name' => 'فهد عبد العزيز الدوسري', 'grade_level' => 'الثالث الثانوي', 'sibling_match_status' => 'new_guardian', 'discount' => 0, 'email' => 'student10@madar.edu'],
            ['academic_code' => 'STU-26-4002', 'branch' => 'RUH-04', 'guardian_nid' => '1088776655', 'full_name' => 'نورة فهد عبد العزيز الدوسري', 'father_name' => 'فهد عبد العزيز الدوسري', 'grade_level' => 'السادس الابتدائي', 'sibling_match_status' => 'exact_match', 'discount' => 15.00, 'email' => 'student11@madar.edu'],
        ];

        $studentsByCode = [];
        foreach ($students as $s) {
            $branchId = $branches[$s['branch']]->id;
            $routeId = $routesByBranch[$s['branch']][0] ?? null;

            DB::table('students')->updateOrInsert(
                ['academic_code' => $s['academic_code']],
                [
                    'branch_id' => $branchId,
                    'guardian_id' => $guardianIds[$s['guardian_nid']] ?? null,
                    'full_name' => $s['full_name'],
                    'father_name_extracted' => $s['father_name'],
                    'grade_level' => $s['grade_level'],
                    'transport_route_id' => $routeId,
                    'sibling_match_status' => $s['sibling_match_status'],
                    'sibling_discount_percent' => $s['discount'],
                    'opening_balance' => 0,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            $student = DB::table('students')->where('academic_code', $s['academic_code'])->first();
            $studentsByCode[$s['academic_code']] = $student;

            DB::table('users')->updateOrInsert(
                ['email' => $s['email']],
                [
                    'name' => $s['full_name'],
                    'branch_id' => $branchId,
                    'guardian_id' => null,
                    'student_id' => $student->id,
                    'role' => 'student',
                    'password' => $passwordHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        return $studentsByCode;
    }

    private function seedEmployeesAttendanceAndPayroll($branches): array
    {
        $now = now();
        $passwordHash = Hash::make('password123');

        $employees = [
            ['code' => 'EMP-KRT-001', 'branch' => 'KRT-01', 'full_name' => 'أ. ندى إبراهيم العلي', 'email' => 'teacher@madar.edu', 'job_title' => 'معلمة رياضيات متقدمة', 'role_code' => 'teacher', 'salary' => 450000, 'hire_date' => '2023-09-01'],
            ['code' => 'EMP-KRT-002', 'branch' => 'KRT-01', 'full_name' => 'أ. خالد الفيزيائي', 'email' => 'physics.teacher@madar.edu', 'job_title' => 'معلم فيزياء وكيمياء', 'role_code' => 'teacher', 'salary' => 430000, 'hire_date' => '2024-01-15'],
            ['code' => 'EMP-KRT-003', 'branch' => 'KRT-01', 'full_name' => 'أ. فاطمة الزهراء', 'email' => 'arabic.teacher@madar.edu', 'job_title' => 'معلمة لغة عربية وتاريخ', 'role_code' => 'teacher', 'salary' => 410000, 'hire_date' => '2022-08-20'],
            ['code' => 'EMP-KRT-004', 'branch' => 'KRT-01', 'full_name' => 'أ. محمد الحسن', 'email' => 'accountant@madar.edu', 'job_title' => 'محاسب الفرع', 'role_code' => 'accountant', 'salary' => 480000, 'hire_date' => '2021-06-01'],
            ['code' => 'EMP-KRT-005', 'branch' => 'KRT-01', 'full_name' => 'أ. ريم عبد الله', 'email' => 'hr@madar.edu', 'job_title' => 'مسؤولة الموارد البشرية', 'role_code' => 'hr_officer', 'salary' => 460000, 'hire_date' => '2022-03-10'],
            ['code' => 'EMP-KRT-006', 'branch' => 'KRT-01', 'full_name' => 'أ. أسماء الطيب', 'email' => 'admissions@madar.edu', 'job_title' => 'مسؤولة القبول والتسجيل', 'role_code' => 'admissions', 'salary' => 390000, 'hire_date' => '2023-04-01'],
            ['code' => 'EMP-KRT-007', 'branch' => 'KRT-01', 'full_name' => 'أ. طلال مكتب الامتحانات', 'email' => 'exam_office@madar.edu', 'job_title' => 'رئيس مكتب الامتحانات', 'role_code' => 'exam_office', 'salary' => 440000, 'hire_date' => '2021-11-01'],
            ['code' => 'EMP-KRT-008', 'branch' => 'KRT-01', 'full_name' => 'أ. عادل أمين المخزن', 'email' => 'storekeeper@madar.edu', 'job_title' => 'أمين المخزن والعهد', 'role_code' => 'storekeeper', 'salary' => 360000, 'hire_date' => '2024-02-01'],
            ['code' => 'EMP-OMD-001', 'branch' => 'OMD-02', 'full_name' => 'أ. سامي الكيميائي', 'email' => 'sami.omd@madar.edu', 'job_title' => 'معلم علوم وكيمياء', 'role_code' => 'teacher', 'salary' => 420000, 'hire_date' => '2023-09-01'],
            ['code' => 'EMP-CAI-001', 'branch' => 'CAI-03', 'full_name' => 'أ. كريم الحاسوب', 'email' => 'kareem.cai@madar.edu', 'job_title' => 'معلم حاسوب ورياضيات', 'role_code' => 'teacher', 'salary' => 14500, 'hire_date' => '2024-09-01'],
            ['code' => 'EMP-RUH-001', 'branch' => 'RUH-04', 'full_name' => 'أ. منصور الإنجليزي', 'email' => 'mansour.ruh@madar.edu', 'job_title' => 'معلم لغة إنجليزية', 'role_code' => 'teacher', 'salary' => 9500, 'hire_date' => '2023-08-15'],
        ];

        $employeesByCode = [];
        foreach ($employees as $emp) {
            $branch = $branches[$emp['branch']];
            DB::table('employees')->updateOrInsert(
                ['employee_code' => $emp['code']],
                [
                    'branch_id' => $branch->id,
                    'full_name' => $emp['full_name'],
                    'email' => $emp['email'],
                    'job_title' => $emp['job_title'],
                    'role_code' => $emp['role_code'],
                    'contract_type' => 'full_time',
                    'basic_salary' => $emp['salary'],
                    'currency_code' => $branch->currency_code,
                    'hire_date' => $emp['hire_date'],
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $record = DB::table('employees')->where('employee_code', $emp['code'])->first();
            $employeesByCode[$emp['code']] = $record;

            // Ensure portal/staff login exists for every seeded employee
            DB::table('users')->updateOrInsert(
                ['email' => $emp['email']],
                [
                    'name' => $emp['full_name'],
                    'branch_id' => $branch->id,
                    'guardian_id' => null,
                    'student_id' => null,
                    'role' => $emp['role_code'],
                    'password' => $passwordHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Barcode employee attendances for yesterday & today
        $dates = [
            $now->copy()->subDay()->toDateString(),
            $now->toDateString(),
        ];
        foreach ($employeesByCode as $idx => $emp) {
            foreach ($dates as $dIdx => $date) {
                $isLate = ($dIdx === 1 && $emp->employee_code === 'EMP-KRT-008');
                DB::table('employee_attendances')->updateOrInsert(
                    ['employee_id' => $emp->id, 'attendance_date' => $date],
                    [
                        'branch_id' => $emp->branch_id,
                        'check_in_at' => $isLate ? '08:12' : '07:28',
                        'check_out_at' => '14:20',
                        'status' => $isLate ? 'late' : 'present',
                        'method' => 'barcode',
                        'notes' => 'تسجيل حضور عبر ماسح الباركود',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        // Payroll runs & items for current month across all 4 branches
        $payrollMonth = $now->format('Y-m');
        foreach ($branches as $branchCode => $branch) {
            $branchEmployees = collect($employeesByCode)->where('branch_id', $branch->id);
            if ($branchEmployees->isEmpty()) {
                continue;
            }

            $totalGross = 0;
            $totalDeductions = 0;
            $totalNet = 0;
            $itemsPayload = [];

            foreach ($branchEmployees as $emp) {
                $basic = (float) $emp->basic_salary;
                $housing = round($basic * 0.15, 2);
                $transport = round($basic * 0.05, 2);
                $allowances = $housing + $transport;
                $socialIns = round($basic * 0.08, 2);
                $tax = round($basic * 0.02, 2);
                $deductions = $socialIns + $tax;
                $net = $basic + $allowances - $deductions;

                $totalGross += ($basic + $allowances);
                $totalDeductions += $deductions;
                $totalNet += $net;

                $itemsPayload[] = [
                    'employee_id' => $emp->id,
                    'basic_salary' => $basic,
                    'housing_allowance' => $housing,
                    'transport_allowance' => $transport,
                    'allowances' => $allowances,
                    'social_insurance_deduction' => $socialIns,
                    'tax_deduction' => $tax,
                    'absence_days' => 0,
                    'absence_deduction' => 0,
                    'deductions' => $deductions,
                    'net_salary' => $net,
                ];
            }

            DB::table('payroll_runs')->updateOrInsert(
                ['branch_id' => $branch->id, 'payroll_month' => $payrollMonth],
                [
                    'total_gross' => $totalGross,
                    'total_deductions' => $totalDeductions,
                    'total_net' => $totalNet,
                    'currency_code' => $branch->currency_code,
                    'status' => 'approved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            $runId = DB::table('payroll_runs')
                ->where('branch_id', $branch->id)
                ->where('payroll_month', $payrollMonth)
                ->value('id');

            foreach ($itemsPayload as $item) {
                DB::table('payroll_items')->updateOrInsert(
                    ['payroll_run_id' => $runId, 'employee_id' => $item['employee_id']],
                    [...$item, 'created_at' => $now, 'updated_at' => $now]
                );
            }
        }

        return $employeesByCode;
    }

    private function seedInventoryAndCustodies($branches, array $employeesByCode): void
    {
        $now = now();

        $inventory = [
            ['sku' => 'SKU-KRT-BK01', 'branch' => 'KRT-01', 'name' => 'كتاب الرياضيات المتقدمة - الثالث الثانوي', 'category' => 'books', 'qty' => 140, 'min' => 25, 'price' => 18000],
            ['sku' => 'SKU-KRT-UN01', 'branch' => 'KRT-01', 'name' => 'الزي المدرسي الرسمي - المرحلة الثانوية', 'category' => 'uniform', 'qty' => 85, 'min' => 20, 'price' => 45000],
            ['sku' => 'SKU-KRT-SP01', 'branch' => 'KRT-01', 'name' => 'أدوات المختبر العلمي - مجموعة الكيمياء', 'category' => 'supplies', 'qty' => 18, 'min' => 10, 'price' => 65000],
            ['sku' => 'SKU-OMD-BK01', 'branch' => 'OMD-02', 'name' => 'كتاب العلوم المتكاملة - الأول المتوسط', 'category' => 'books', 'qty' => 95, 'min' => 15, 'price' => 14000],
            ['sku' => 'SKU-CAI-BK01', 'branch' => 'CAI-03', 'name' => 'كتاب الحاسوب والبرمجة - الثالث الثانوي', 'category' => 'books', 'qty' => 60, 'min' => 10, 'price' => 350],
            ['sku' => 'SKU-RUH-UN01', 'branch' => 'RUH-04', 'name' => 'الزي المدرسي - فرع الرياض', 'category' => 'uniform', 'qty' => 70, 'min' => 15, 'price' => 220],
        ];

        foreach ($inventory as $item) {
            if (!isset($branches[$item['branch']])) {
                continue;
            }
            $branch = $branches[$item['branch']];
            DB::table('inventory_items')->updateOrInsert(
                ['sku' => $item['sku']],
                [
                    'branch_id' => $branch->id,
                    'name' => $item['name'],
                    'category' => $item['category'],
                    'quantity_on_hand' => $item['qty'],
                    'min_threshold' => $item['min'],
                    'unit_price' => $item['price'],
                    'currency_code' => $branch->currency_code,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        $custodies = [
            ['asset_tag' => 'AST-KRT-001', 'branch' => 'KRT-01', 'emp' => 'EMP-KRT-001', 'asset_name' => 'جهاز لوحي تفاعلي للشرح الصفي', 'date' => '2026-09-01', 'status' => 'assigned'],
            ['asset_tag' => 'AST-KRT-002', 'branch' => 'KRT-01', 'emp' => 'EMP-KRT-008', 'asset_name' => 'ماسح باركود الحضور والانصراف', 'date' => '2026-09-01', 'status' => 'assigned'],
            ['asset_tag' => 'AST-KRT-003', 'branch' => 'KRT-01', 'emp' => 'EMP-KRT-004', 'asset_name' => 'طابعة إيصالات مالية حرارية', 'date' => '2026-09-05', 'status' => 'assigned'],
            ['asset_tag' => 'AST-OMD-001', 'branch' => 'OMD-02', 'emp' => 'EMP-OMD-001', 'asset_name' => 'جهاز عرض بروجكتر للمختبر', 'date' => '2026-09-10', 'status' => 'assigned'],
        ];

        foreach ($custodies as $c) {
            if (!isset($branches[$c['branch']], $employeesByCode[$c['emp']])) {
                continue;
            }
            DB::table('asset_custodies')->updateOrInsert(
                ['asset_tag' => $c['asset_tag']],
                [
                    'branch_id' => $branches[$c['branch']]->id,
                    'employee_id' => $employeesByCode[$c['emp']]->id,
                    'asset_name' => $c['asset_name'],
                    'assigned_date' => $c['date'],
                    'returned_date' => null,
                    'status' => $c['status'],
                    'notes' => 'عهدة رسمية مفعلة للعام الدراسي ' . self::ACADEMIC_YEAR,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function seedCoursesLessonsAndVisuals($branches): array
    {
        $now = now();
        $teacherUserId = DB::table('users')->where('email', 'teacher@madar.edu')->value('id') ?? 1;

        $coursesData = [
            // High School - KRT-01
            ['key' => 'krt_hs_math', 'branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. ندى إبراهيم العلي', 'desc' => 'التفاضل والتكامل والاحتمالات للشهادة الثانوية', 'color' => 'academic', 'lessons' => [
                ['order' => 1, 'unit' => 'الوحدة الأولى: النهايات والاتصال', 'title' => 'مفهوم النهايات وحسابها جبرياً', 'summary' => 'شرح قواعد النهايات والأمثلة التطبيقية'],
                ['order' => 2, 'unit' => 'الوحدة الثانية: التفاضل', 'title' => 'المشتقة الأولى وتطبيقاتها الهندسية', 'summary' => 'قواعد الاشتقاق ومعادلة المماس والعمودي'],
            ]],
            ['key' => 'krt_hs_physics', 'branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الفيزياء', 'teacher' => 'أ. خالد الفيزيائي', 'desc' => 'الحركة الدائرية والكهرباء والمغناطيسية', 'color' => 'emerald', 'lessons' => [
                ['order' => 1, 'unit' => 'الوحدة الأولى: الميكانيكا', 'title' => 'الحركة الدائرية المنتظمة وقوة الجذب المركزي', 'summary' => 'العلاقة بين السرعة الزاوية والخطية والتسارع المركزي'],
                ['order' => 2, 'unit' => 'الوحدة الثانية: الكهرومغناطيسية', 'title' => 'قانون فاراداي للحث الكهرومغناطيسي', 'summary' => 'توليد القوة الدافعة الكهربائية المستحثة واتجاهها'],
            ]],
            ['key' => 'krt_hs_chem', 'branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الكيمياء', 'teacher' => 'أ. خالد الفيزيائي', 'desc' => 'الكيمياء العضوية والاتزان الكيميائي', 'color' => 'gold', 'lessons' => [
                ['order' => 1, 'unit' => 'الوحدة الأولى: الاتزان', 'title' => 'مبدأ لوشاتيلييه وتوازن التفاعلات', 'summary' => 'تأثير التركيز والضغط والحرارة على موضع الاتزان'],
                ['order' => 2, 'unit' => 'الوحدة الثانية: الكيمياء العضوية', 'title' => 'الهيدروكربونات والمجموعات الوظيفية', 'summary' => 'تصنيف الألكانات والألكينات والكحولات'],
            ]],
            ['key' => 'krt_hs_bio', 'branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الأحياء', 'teacher' => 'أ. سامي الكيميائي', 'desc' => 'الوراثة والانقسام الخلوي والتنفس', 'color' => 'teal', 'lessons' => [
                ['order' => 1, 'unit' => 'الوحدة الأولى: الخلية', 'title' => 'دورة حياة الخلية والانقسام المتساوي', 'summary' => 'مراحل الطور البيني والتمهيدي والاستوائي والانفصالي والنهائي'],
                ['order' => 2, 'unit' => 'الوحدة الثانية: الوراثة', 'title' => 'تضاعف الحمض النووي DNA', 'summary' => 'آلية النسخ وبناء البروتينات في الخلية'],
            ]],
            ['key' => 'krt_hs_arab', 'branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'اللغة العربية', 'teacher' => 'أ. فاطمة الزهراء', 'desc' => 'البلاغة والنحو والأدب العربي', 'color' => 'academic', 'lessons' => [
                ['order' => 1, 'unit' => 'النحو', 'title' => 'أسلوب الاختصاص والإغراء والتحذير', 'summary' => 'إعراب الاسم المختص وصوره الثلاث'],
                ['order' => 2, 'unit' => 'البلاغة', 'title' => 'التشبيه البليغ والاستعارة المكنية', 'summary' => 'تحليل الصور البيانية وأثرها في المعنى'],
            ]],
            // Middle School - KRT-01 & OMD-02
            ['key' => 'krt_ms_history', 'branch' => 'KRT-01', 'grade' => 'الثالث المتوسط', 'subject' => 'التاريخ', 'teacher' => 'أ. فاطمة الزهراء', 'desc' => 'التاريخ الإسلامي والحديث وحضارات وادي النيل', 'color' => 'gold', 'lessons' => [
                ['order' => 1, 'unit' => 'الحضارات القديمة', 'title' => 'مملكة كوش وحضارة مروي', 'summary' => 'التطور العمراني وصناعة الحديد والتجارة في مروي'],
                ['order' => 2, 'unit' => 'التاريخ الحديث', 'title' => 'طرق التجارة التاريخية في البحر الأحمر', 'summary' => 'تأثير الموانئ السودانية والمصرية على التبادل الثقافي'],
            ]],
            ['key' => 'omd_ms_math', 'branch' => 'OMD-02', 'grade' => 'الأول المتوسط', 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. سامي الكيميائي', 'desc' => 'الجبر والهندسة المستوية للمرحلة المتوسطة', 'color' => 'academic', 'lessons' => [
                ['order' => 1, 'unit' => 'الجبر', 'title' => 'المعادلات الخطية من الدرجة الأولى', 'summary' => 'حل المعادلات ذات المجهول الواحد وتطبيقاتها'],
            ]],
            // Primary School - KRT-01
            ['key' => 'krt_pr_cs', 'branch' => 'KRT-01', 'grade' => 'الثالث الابتدائي', 'subject' => 'الحاسوب', 'teacher' => 'أ. كريم الحاسوب', 'desc' => 'مبادئ الحاسوب والتفكير المنطقي', 'color' => 'teal', 'lessons' => [
                ['order' => 1, 'unit' => 'أساسيات الحاسوب', 'title' => 'مكونات الحاسوب المادية والبرمجية', 'summary' => 'التعرف على وحدات الإدخال والإخراج والمعالجة'],
            ]],
            ['key' => 'krt_pr_eng', 'branch' => 'KRT-01', 'grade' => 'السادس الابتدائي', 'subject' => 'اللغة الإنجليزية', 'teacher' => 'أ. منصور الإنجليزي', 'desc' => 'القواعد والمحادثة والقراءة الأساسية', 'color' => 'emerald', 'lessons' => [
                ['order' => 1, 'unit' => 'Unit 1: Daily Routine', 'title' => 'Present Simple & Adverbs of Frequency', 'summary' => 'استخدام المضارع البسيط للتعبير عن العادات اليومية'],
            ]],
            // Cairo & Riyadh
            ['key' => 'cai_hs_cs', 'branch' => 'CAI-03', 'grade' => 'الثالث الثانوي', 'subject' => 'الحاسوب', 'teacher' => 'أ. كريم الحاسوب', 'desc' => 'هياكل البيانات والخوارزميات', 'color' => 'teal', 'lessons' => [
                ['order' => 1, 'unit' => 'الخوارزميات', 'title' => 'خوارزميات البحث والفرز', 'summary' => 'مقارنة البحث الخطي والثنائي وكفاءة التنفيذ'],
            ]],
            ['key' => 'ruh_hs_eng', 'branch' => 'RUH-04', 'grade' => 'الثالث الثانوي', 'subject' => 'اللغة الإنجليزية', 'teacher' => 'أ. منصور الإنجليزي', 'desc' => 'Academic Writing & Reading Comprehension', 'color' => 'emerald', 'lessons' => [
                ['order' => 1, 'unit' => 'Unit 1: Academic Essays', 'title' => 'Structuring Argumentative Paragraphs', 'summary' => 'كتابة الفقرة الجدلية مع الأدلة والأمثلة'],
            ]],
        ];

        $coursesByKey = [];
        $lessonIdsByKey = [];

        foreach ($coursesData as $c) {
            if (!isset($branches[$c['branch']])) {
                continue;
            }
            $branchId = $branches[$c['branch']]->id;

            DB::table('courses')->updateOrInsert(
                ['branch_id' => $branchId, 'grade_level' => $c['grade'], 'subject_name' => $c['subject']],
                [
                    'teacher_name' => $c['teacher'],
                    'description' => $c['desc'],
                    'color_token' => $c['color'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            $courseId = DB::table('courses')
                ->where('branch_id', $branchId)
                ->where('grade_level', $c['grade'])
                ->where('subject_name', $c['subject'])
                ->value('id');
            $coursesByKey[$c['key']] = $courseId;

            foreach ($c['lessons'] as $l) {
                DB::table('lessons')->updateOrInsert(
                    ['course_id' => $courseId, 'lesson_order' => $l['order']],
                    [
                        'unit_name' => $l['unit'],
                        'title' => $l['title'],
                        'content_summary' => $l['summary'],
                        'ai_summary' => 'ملخص معتمد: ' . $l['summary'],
                        'ai_summary_approved' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
                $lessonId = DB::table('lessons')
                    ->where('course_id', $courseId)
                    ->where('lesson_order', $l['order'])
                    ->value('id');
                $lessonIdsByKey[$c['key']][$l['order']] = $lessonId;
            }

            // Seed assignment for each course
            DB::table('assignments')->updateOrInsert(
                ['course_id' => $courseId, 'title' => 'واجب تطبيقي: ' . $c['lessons'][0]['title']],
                [
                    'branch_id' => $branchId,
                    'description' => 'حل التمارين التطبيقية ومراجعة الملخص التفاعلي للدرس.',
                    'due_date' => $now->copy()->addDays(7)->toDateString(),
                    'max_score' => 20.00,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Pre-approved Flashcards
        $flashcards = [
            ['course' => 'krt_hs_math', 'lesson_order' => 1, 'front' => 'ما شرط وجود النهاية عند نقطة؟', 'back' => 'تساوي النهاية اليمنى مع النهاية اليسرى عند تلك النقطة.'],
            ['course' => 'krt_hs_math', 'lesson_order' => 2, 'front' => 'ما التفسير الهندسي للمشتقة الأولى؟', 'back' => 'ميل المماس لمنحنى الدالة عند نقطة التماس.'],
            ['course' => 'krt_hs_physics', 'lesson_order' => 1, 'front' => 'ما اتجاه التسارع المركزي في الحركة الدائرية المنتظمة؟', 'back' => 'يتجه دائماً نحو مركز المسار الدائري عمودياً على متجه السرعة.'],
            ['course' => 'krt_hs_chem', 'lesson_order' => 1, 'front' => 'ماذا ينص مبدأ لوشاتيلييه؟', 'back' => 'إذا أُجري تغيير في ظروف نظام متزن فإن النظام يميل إلى إزاحة موضع الاتزان لتقليل أثر التغيير.'],
            ['course' => 'krt_hs_bio', 'lesson_order' => 1, 'front' => 'ما عدد الخلايا الناتجة عن الانقسام المتساوي؟', 'back' => 'خليتان متطابقتان وراثياً تحتوي كل منهما على نفس عدد الكروموسومات في الخلية الأم.'],
            ['course' => 'krt_ms_history', 'lesson_order' => 1, 'front' => 'بماذا اشتُهرت مدينة مروي الأثرية؟', 'back' => 'بصناعة الحديد والأهرامات النوبية والتجارة مع البحر الأحمر ووادي النيل.'],
        ];

        foreach ($flashcards as $fc) {
            if (!isset($coursesByKey[$fc['course']])) {
                continue;
            }
            $courseId = $coursesByKey[$fc['course']];
            $branchId = DB::table('courses')->where('id', $courseId)->value('branch_id');
            $lessonId = $lessonIdsByKey[$fc['course']][$fc['lesson_order']] ?? null;

            DB::table('flashcards')->updateOrInsert(
                ['course_id' => $courseId, 'front_text' => $fc['front']],
                [
                    'branch_id' => $branchId,
                    'lesson_id' => $lessonId,
                    'ai_generation_id' => null,
                    'back_text' => $fc['back'],
                    'is_approved' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Pre-approved Interactive Visual Assets matching InteractiveVisualWidget schema
        $visualAssets = [
            [
                'course' => 'krt_hs_math',
                'lesson_order' => 1,
                'title' => 'خطوات حساب النهايات جبرياً',
                'caption_ar' => 'مخطط تفاعلي يوضح تسلسل خطوات إيجاد نهاية الدالة ومعالجة حالات عدم التعيين.',
                'payload' => [
                    'scene_type' => 'step_flow',
                    'title_ar' => 'خطوات حساب النهايات جبرياً',
                    'summary_ar' => 'ابدأ بالتعويض المباشر ثم اختر أسلوب المعالجة الجبرية المناسب عند ظهور 0/0.',
                    'nodes' => [
                        ['id' => 'n1', 'title_ar' => 'التعويض المباشر', 'subtitle_ar' => 'الخطوة الأولى', 'detail_ar' => 'عوض بقيمة س مباشرة في البسط والمقام؛ إذا نتج عدد حقيقي فهو النهاية.', 'icon_key' => 'math', 'color_token' => 'academic'],
                        ['id' => 'n2', 'title_ar' => 'فحص حالة 0/0', 'subtitle_ar' => 'كمية غير معينة', 'detail_ar' => 'إذا كان الناتج 0/0 ننتقل للتحليل أو الضرب في المرافق أو القسمة على أعلى أس.', 'icon_key' => 'compare', 'color_token' => 'gold'],
                        ['id' => 'n3', 'title_ar' => 'التحليل والاختصار', 'subtitle_ar' => 'حذف العامل الصفري', 'detail_ar' => 'حلل البسط والمقام واختصر العامل المشترك الذي سبب الصفر.', 'icon_key' => 'science', 'color_token' => 'emerald'],
                        ['id' => 'n4', 'title_ar' => 'الناتج النهائي', 'subtitle_ar' => 'التعويض بعد التبسيط', 'detail_ar' => 'أعد التعويض في العبارة المبسطة للحصول على قيمة النهاية الدقيقة.', 'icon_key' => 'book', 'color_token' => 'teal'],
                    ],
                    'edges' => [
                        ['from' => 'n1', 'to' => 'n2', 'label_ar' => 'عند 0/0'],
                        ['from' => 'n2', 'to' => 'n3', 'label_ar' => 'تبسيط جبري'],
                        ['from' => 'n3', 'to' => 'n4', 'label_ar' => 'تعويض نهائي'],
                    ],
                ],
            ],
            [
                'course' => 'krt_hs_bio',
                'lesson_order' => 1,
                'title' => 'دورة حياة الخلية والانقسام المتساوي',
                'caption_ar' => 'مخطط دوري تفاعلي لمراحل دورة الخلية وانقسام النواة.',
                'payload' => [
                    'scene_type' => 'cycle',
                    'title_ar' => 'دورة حياة الخلية والانقسام المتساوي',
                    'summary_ar' => 'تستعد الخلية بمضاعفة مادتها الوراثية ثم تمر بأربعة أطوار منتظمة لإنتاج خليتين متطابقتين.',
                    'nodes' => [
                        ['id' => 'c1', 'title_ar' => 'الطور البيني', 'subtitle_ar' => 'النمو والتضاعف', 'detail_ar' => 'تضاعف المادة الوراثية DNA وتجهيز العضيات للانقسام.', 'icon_key' => 'science', 'color_token' => 'academic'],
                        ['id' => 'c2', 'title_ar' => 'الطور التمهيدي', 'subtitle_ar' => 'تكثف الكروموسومات', 'detail_ar' => 'تظهر الكروموسومات بوضوح ويختفي الغلاف النووي وتتشكل خيوط المغزل.', 'icon_key' => 'atom', 'color_token' => 'emerald'],
                        ['id' => 'c3', 'title_ar' => 'الطور الاستوائي', 'subtitle_ar' => 'الاصطفاف الوسطي', 'detail_ar' => 'تصطف الكروموسومات على خط استواء الخلية متصلة بخيوط المغزل.', 'icon_key' => 'compare', 'color_token' => 'gold'],
                        ['id' => 'c4', 'title_ar' => 'الطور الانفصالي والنهائي', 'subtitle_ar' => 'انقسام السيتوبلازم', 'detail_ar' => 'تنفصل الكروماتيدات الشقيقة نحو القطبين وتتشكل خليتان جديدتان.', 'icon_key' => 'lab', 'color_token' => 'teal'],
                    ],
                    'edges' => [
                        ['from' => 'c1', 'to' => 'c2', 'label_ar' => 'بدء الانقسام'],
                        ['from' => 'c2', 'to' => 'c3', 'label_ar' => 'اصطفاف'],
                        ['from' => 'c3', 'to' => 'c4', 'label_ar' => 'انفصال'],
                        ['from' => 'c4', 'to' => 'c1', 'label_ar' => 'دورة جديدة'],
                    ],
                ],
            ],
            [
                'course' => 'krt_ms_history',
                'lesson_order' => 1,
                'title' => 'الخط الزمني لحضارة كوش ومروي',
                'caption_ar' => 'تسلسل زمني لأبرز محطات الحضارة النوبية القديمة.',
                'payload' => [
                    'scene_type' => 'timeline',
                    'title_ar' => 'الخط الزمني لحضارة كوش ومروي',
                    'summary_ar' => 'تطور المملكة الكوشية من نبتة إلى ازدهار مروي كمركز لصناعة الحديد.',
                    'nodes' => [
                        ['id' => 't1', 'title_ar' => 'نبتة وبداية كوش', 'subtitle_ar' => '750 ق.م', 'detail_ar' => 'تأسيس المملكة الكوشية القوية وامتداد نفوذها على وادي النيل.', 'icon_key' => 'history', 'color_token' => 'gold'],
                        ['id' => 't2', 'title_ar' => 'الانتقال إلى مروي', 'subtitle_ar' => '590 ق.م', 'detail_ar' => 'اختيار مروي عاصمة جديدة لموقعها الزراعي وتوفر خام الحديد.', 'icon_key' => 'time', 'color_token' => 'academic'],
                        ['id' => 't3', 'title_ar' => 'الكتابة المروية والحديد', 'subtitle_ar' => '300 ق.م', 'detail_ar' => 'ابتكار الأبجدية المروية وازدهار تعدين الحديد والتجارة الدولية.', 'icon_key' => 'book', 'color_token' => 'emerald'],
                    ],
                    'edges' => [
                        ['from' => 't1', 'to' => 't2', 'label_ar' => 'نقل العاصمة'],
                        ['from' => 't2', 'to' => 't3', 'label_ar' => 'الازدهار الحضاري'],
                    ],
                ],
            ],
            [
                'course' => 'cai_hs_cs',
                'lesson_order' => 1,
                'title' => 'مقارنة البحث الخطي والبحث الثنائي',
                'caption_ar' => 'بطاقة مقارنة تفاعلية بين خوارزميتي البحث من حيث الشرط والتعقيد الزمني.',
                'payload' => [
                    'scene_type' => 'comparison',
                    'title_ar' => 'مقارنة البحث الخطي والبحث الثنائي',
                    'summary_ar' => 'الفرق الجوهري في ترتيب البيانات وسرعة الوصول للعنصر المطلوب.',
                    'nodes' => [
                        ['id' => 'cmp1', 'title_ar' => 'البحث الخطي (Linear)', 'subtitle_ar' => 'O(n) - لا يشترط الترتيب', 'detail_ar' => 'يفحص العناصر بالتتابع من البداية للنهاية؛ مناسب للقوائم الصغيرة أو غير المرتبة.', 'icon_key' => 'compare', 'color_token' => 'gold'],
                        ['id' => 'cmp2', 'title_ar' => 'البحث الثنائي (Binary)', 'subtitle_ar' => 'O(log n) - يشترط الترتيب', 'detail_ar' => 'يقسم القائمة المرتبة إلى نصفين في كل خطوة؛ فائق السرعة للبيانات الكبيرة.', 'icon_key' => 'science', 'color_token' => 'academic'],
                    ],
                    'edges' => [
                        ['from' => 'cmp1', 'to' => 'cmp2', 'label_ar' => 'تحسين الأداء بالترتيب'],
                    ],
                ],
            ],
        ];

        foreach ($visualAssets as $va) {
            if (!isset($coursesByKey[$va['course']])) {
                continue;
            }
            $courseId = $coursesByKey[$va['course']];
            $branchId = DB::table('courses')->where('id', $courseId)->value('branch_id');
            $lessonId = $lessonIdsByKey[$va['course']][$va['lesson_order']] ?? null;

            DB::table('lesson_visual_assets')->updateOrInsert(
                ['course_id' => $courseId, 'title' => $va['title']],
                [
                    'branch_id' => $branchId,
                    'lesson_id' => $lessonId,
                    'ai_generation_id' => null,
                    'kind' => 'interactive_json',
                    'caption_ar' => $va['caption_ar'],
                    'prompt_en' => null,
                    'payload_json' => json_encode($va['payload'], JSON_UNESCAPED_UNICODE),
                    'file_path' => null,
                    'status' => 'approved',
                    'created_by_user_id' => $teacherUserId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        return $coursesByKey;
    }

    private function seedTimetables($branches): void
    {
        $now = now();

        // Conflict-free slots per branch:
        // Unique on (branch_id, day_of_week, period_number, teacher_name)
        // Unique on (branch_id, day_of_week, period_number, room_name)
        // Unique on (branch_id, grade_level, day_of_week, period_number)
        $slots = [
            // KRT-01: الثالث الثانوي (Room A-101)
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'sun', 'period' => 1, 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. ندى إبراهيم العلي', 'room' => 'قاعة أ-101'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'sun', 'period' => 2, 'subject' => 'الفيزياء', 'teacher' => 'أ. خالد الفيزيائي', 'room' => 'قاعة أ-101'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'mon', 'period' => 1, 'subject' => 'الكيمياء', 'teacher' => 'أ. خالد الفيزيائي', 'room' => 'مختبر العلوم'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'tue', 'period' => 1, 'subject' => 'الأحياء', 'teacher' => 'أ. سامي الكيميائي', 'room' => 'قاعة أ-101'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'wed', 'period' => 1, 'subject' => 'اللغة العربية', 'teacher' => 'أ. فاطمة الزهراء', 'room' => 'قاعة أ-101'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'day' => 'thu', 'period' => 1, 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. ندى إبراهيم العلي', 'room' => 'قاعة أ-101'],

            // KRT-01: الثالث المتوسط (Room B-201) - non-conflicting teachers & rooms
            ['branch' => 'KRT-01', 'grade' => 'الثالث المتوسط', 'day' => 'sun', 'period' => 1, 'subject' => 'التاريخ', 'teacher' => 'أ. فاطمة الزهراء', 'room' => 'قاعة ب-201'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث المتوسط', 'day' => 'sun', 'period' => 2, 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. ندى إبراهيم العلي', 'room' => 'قاعة ب-201'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث المتوسط', 'day' => 'mon', 'period' => 2, 'subject' => 'الحاسوب', 'teacher' => 'أ. كريم الحاسوب', 'room' => 'معمل الحاسوب'],

            // KRT-01: السادس الابتدائي (Room C-301)
            ['branch' => 'KRT-01', 'grade' => 'السادس الابتدائي', 'day' => 'sun', 'period' => 1, 'subject' => 'اللغة الإنجليزية', 'teacher' => 'أ. منصور الإنجليزي', 'room' => 'قاعة ج-301'],
            ['branch' => 'KRT-01', 'grade' => 'السادس الابتدائي', 'day' => 'tue', 'period' => 2, 'subject' => 'الحاسوب', 'teacher' => 'أ. كريم الحاسوب', 'room' => 'معمل الحاسوب'],

            // OMD-02: الأول المتوسط
            ['branch' => 'OMD-02', 'grade' => 'الأول المتوسط', 'day' => 'sun', 'period' => 1, 'subject' => 'الرياضيات المتقدمة', 'teacher' => 'أ. سامي الكيميائي', 'room' => 'قاعة أمدرمان-1'],
            ['branch' => 'OMD-02', 'grade' => 'الأول المتوسط', 'day' => 'mon', 'period' => 1, 'subject' => 'الكيمياء', 'teacher' => 'أ. سامي الكيميائي', 'room' => 'مختبر أمدرمان'],
        ];

        foreach ($slots as $slot) {
            if (!isset($branches[$slot['branch']])) {
                continue;
            }
            $branchId = $branches[$slot['branch']]->id;
            DB::table('timetable_slots')->updateOrInsert(
                [
                    'branch_id' => $branchId,
                    'grade_level' => $slot['grade'],
                    'day_of_week' => $slot['day'],
                    'period_number' => $slot['period'],
                ],
                [
                    'subject_name' => $slot['subject'],
                    'teacher_name' => $slot['teacher'],
                    'room_name' => $slot['room'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function seedExamsAndQuestionBank($branches, array $studentsByCode): void
    {
        $now = now();
        $teacherUserId = DB::table('users')->where('email', 'teacher@madar.edu')->value('id') ?? 1;

        $examsData = [
            ['key' => 'krt_math_mid', 'branch' => 'KRT-01', 'title' => 'امتحان منتصف الفصل - الرياضيات المتقدمة', 'subject' => 'الرياضيات المتقدمة', 'grade' => 'الثالث الثانوي', 'date' => $now->copy()->addDays(10)->toDateString(), 'max_score' => 100],
            ['key' => 'krt_phys_mid', 'branch' => 'KRT-01', 'title' => 'امتحان منتصف الفصل - الفيزياء', 'subject' => 'الفيزياء', 'grade' => 'الثالث الثانوي', 'date' => $now->copy()->addDays(12)->toDateString(), 'max_score' => 100],
            ['key' => 'krt_hist_mid', 'branch' => 'KRT-01', 'title' => 'امتحان منتصف الفصل - التاريخ', 'subject' => 'التاريخ', 'grade' => 'الثالث المتوسط', 'date' => $now->copy()->addDays(14)->toDateString(), 'max_score' => 50],
            ['key' => 'krt_eng_mid', 'branch' => 'KRT-01', 'title' => 'امتحان الفترة الأولى - اللغة الإنجليزية', 'subject' => 'اللغة الإنجليزية', 'grade' => 'السادس الابتدائي', 'date' => $now->copy()->addDays(15)->toDateString(), 'max_score' => 50],
            ['key' => 'omd_math_mid', 'branch' => 'OMD-02', 'title' => 'امتحان الشهر الأول - الرياضيات', 'subject' => 'الرياضيات المتقدمة', 'grade' => 'الأول المتوسط', 'date' => $now->copy()->addDays(11)->toDateString(), 'max_score' => 50],
        ];

        $examIds = [];
        foreach ($examsData as $e) {
            if (!isset($branches[$e['branch']])) {
                continue;
            }
            $branchId = $branches[$e['branch']]->id;
            DB::table('exams')->updateOrInsert(
                ['branch_id' => $branchId, 'title' => $e['title'], 'academic_year' => self::ACADEMIC_YEAR],
                [
                    'subject_name' => $e['subject'],
                    'grade_level' => $e['grade'],
                    'exam_date' => $e['date'],
                    'duration_minutes' => 90,
                    'max_score' => $e['max_score'],
                    'created_by_user_id' => $teacherUserId,
                    'allow_exam_office_print' => true,
                    'teacher_notes' => 'الالتزام بكتابة خطوات الحل بوضوح.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $examIds[$e['key']] = DB::table('exams')
                ->where('branch_id', $branchId)
                ->where('title', $e['title'])
                ->where('academic_year', self::ACADEMIC_YEAR)
                ->value('id');
        }

        // Exam Questions
        $questions = [
            ['exam' => 'krt_math_mid', 'order' => 1, 'type' => 'mcq', 'section' => 'القسم الأول: الاختيار من متعدد', 'text' => 'ما قيمة نهاية (س² - 4) / (س - 2) عندما س تقترب من 2؟', 'options' => ['2', '4', '0', 'غير معرفة'], 'answer' => '4', 'marks' => 5, 'lines' => 1],
            ['exam' => 'krt_math_mid', 'order' => 2, 'type' => 'essay', 'section' => 'القسم الثاني: المسائل المقالية', 'text' => 'أوجد معادلة المماس لمنحنى الدالة د(س) = س³ - 3س عند النقطة (2، 2).', 'options' => null, 'answer' => 'ص - 2 = 9(س - 2)', 'marks' => 10, 'lines' => 5],
            ['exam' => 'krt_phys_mid', 'order' => 1, 'type' => 'true_false', 'section' => 'صح أم خطأ', 'text' => 'يتناسب التسارع المركزي طردياً مع مربع السرعة الخطية وعكسياً مع نصف القطر.', 'options' => ['صح', 'خطأ'], 'answer' => 'صح', 'marks' => 3, 'lines' => 1],
            ['exam' => 'krt_hist_mid', 'order' => 1, 'type' => 'short_answer', 'section' => 'أسئلة قصيرة', 'text' => 'اذكر عاملين ساهما في ازدهار صناعة الحديد في مملكة مروي.', 'options' => null, 'answer' => 'توفر خام الحديد والغابات لتوفير الوقود', 'marks' => 5, 'lines' => 3],
        ];

        foreach ($questions as $q) {
            if (!isset($examIds[$q['exam']])) {
                continue;
            }
            $examId = $examIds[$q['exam']];
            $branchId = DB::table('exams')->where('id', $examId)->value('branch_id');
            DB::table('exam_questions')->updateOrInsert(
                ['exam_id' => $examId, 'question_order' => $q['order']],
                [
                    'branch_id' => $branchId,
                    'question_type' => $q['type'],
                    'section_title' => $q['section'],
                    'question_text' => $q['text'],
                    'options' => $q['options'] ? json_encode($q['options'], JSON_UNESCAPED_UNICODE) : null,
                    'correct_answer' => $q['answer'],
                    'marks' => $q['marks'],
                    'lines_count' => $q['lines'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Exam Grades
        $grades = [
            ['exam' => 'krt_math_mid', 'student' => 'STU-26-1001', 'subject' => 'الرياضيات المتقدمة', 'score' => 94.5, 'letter' => 'A+'],
            ['exam' => 'krt_phys_mid', 'student' => 'STU-26-1001', 'subject' => 'الفيزياء', 'score' => 89.0, 'letter' => 'A'],
            ['exam' => 'krt_hist_mid', 'student' => 'STU-26-1002', 'subject' => 'التاريخ', 'score' => 45.0, 'letter' => 'A'],
            ['exam' => 'krt_eng_mid', 'student' => 'STU-26-1003', 'subject' => 'اللغة الإنجليزية', 'score' => 47.0, 'letter' => 'A+'],
            ['exam' => 'omd_math_mid', 'student' => 'STU-26-2001', 'subject' => 'الرياضيات المتقدمة', 'score' => 42.5, 'letter' => 'B+'],
        ];

        foreach ($grades as $gr) {
            if (!isset($examIds[$gr['exam']], $studentsByCode[$gr['student']])) {
                continue;
            }
            $student = $studentsByCode[$gr['student']];
            DB::table('exam_grades')->updateOrInsert(
                ['exam_id' => $examIds[$gr['exam']], 'student_id' => $student->id, 'subject_name' => $gr['subject']],
                [
                    'branch_id' => $student->branch_id,
                    'score' => $gr['score'],
                    'grade_letter' => $gr['letter'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Question Bank
        $bankItems = [
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الرياضيات المتقدمة', 'type' => 'mcq', 'difficulty' => 'medium', 'text' => 'مشتقة الدالة د(س) = جتا(2س) هي:', 'options' => ['2 جا(2س)', '-2 جا(2س)', 'جا(2س)', '-جا(2س)'], 'answer' => '-2 جا(2س)'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الفيزياء', 'type' => 'mcq', 'difficulty' => 'easy', 'text' => 'وحدة قياس الفيض المغناطيسي في النظام الدولي هي:', 'options' => ['تسلا', 'ويبر', 'أمبير', 'فولت'], 'answer' => 'ويبر'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الكيمياء', 'type' => 'true_false', 'difficulty' => 'easy', 'text' => 'تزداد قيمة ثابت الاتزان بتغير الضغط عند ثبوت درجة الحرارة.', 'options' => ['صح', 'خطأ'], 'answer' => 'خطأ'],
            ['branch' => 'KRT-01', 'grade' => 'الثالث الثانوي', 'subject' => 'الأحياء', 'type' => 'essay', 'difficulty' => 'hard', 'text' => 'قارن بين الانقسام المتساوي والانقسام المنصف من حيث عدد الخلايا الناتجة والكروموسومات.', 'options' => null, 'answer' => 'المتساوي: خليتان 2n، المنصف: أربع خلايا n'],
            ['branch' => 'CAI-03', 'grade' => 'الثالث الثانوي', 'subject' => 'الحاسوب', 'type' => 'mcq', 'difficulty' => 'medium', 'text' => 'ما التعقيد الزمني لخوارزمية البحث الثنائي في أسوأ الحالات؟', 'options' => ['O(1)', 'O(log n)', 'O(n)', 'O(n²)'], 'answer' => 'O(log n)'],
        ];

        foreach ($bankItems as $item) {
            if (!isset($branches[$item['branch']])) {
                continue;
            }
            $branchId = $branches[$item['branch']]->id;
            DB::table('question_bank')->updateOrInsert(
                ['branch_id' => $branchId, 'subject_name' => $item['subject'], 'question_text' => $item['text']],
                [
                    'grade_level' => $item['grade'],
                    'options' => $item['options'] ? json_encode($item['options'], JSON_UNESCAPED_UNICODE) : null,
                    'question_type' => $item['type'],
                    'difficulty' => $item['difficulty'],
                    'answer_key' => $item['answer'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function seedAttendanceAndBehavior($branches, array $studentsByCode): void
    {
        $now = now();
        $teacherUserId = DB::table('users')->where('email', 'teacher@madar.edu')->value('id');
        $dates = [
            $now->copy()->subDays(2)->toDateString(),
            $now->copy()->subDay()->toDateString(),
            $now->toDateString(),
        ];

        foreach ($studentsByCode as $code => $student) {
            foreach ($dates as $dIdx => $date) {
                $status = ($dIdx === 1 && $code === 'STU-26-1002') ? 'late' : 'present';
                DB::table('attendances')->updateOrInsert(
                    ['student_id' => $student->id, 'attendance_date' => $date],
                    [
                        'branch_id' => $student->branch_id,
                        'status' => $status,
                        'parent_notified' => false,
                        'notes' => $status === 'late' ? 'تأخر 10 دقائق عن الطابور الصباحي' : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        $behaviors = [
            ['student' => 'STU-26-1001', 'type' => 'positive', 'title' => 'تفوق ومشاركة متميزة في أولمبياد الرياضيات', 'notes' => 'تمثيل مشرف للمدرسة في المسابقة الإقليمية.'],
            ['student' => 'STU-26-1002', 'type' => 'positive', 'title' => 'المبادرة في تنظيم النشاط الثقافي', 'notes' => 'مشاركة فعالة في الإذاعة المدرسية.'],
            ['student' => 'STU-26-2001', 'type' => 'warning', 'title' => 'تنبيه بشأن إحضار الأدوات المدرسية', 'notes' => 'تم التنبيه بضرورة إحضار أدوات الهندسة كاملة.'],
        ];

        foreach ($behaviors as $b) {
            if (!isset($studentsByCode[$b['student']])) {
                continue;
            }
            $student = $studentsByCode[$b['student']];
            DB::table('behavior_records')->updateOrInsert(
                ['student_id' => $student->id, 'title' => $b['title']],
                [
                    'branch_id' => $student->branch_id,
                    'recorded_by' => $teacherUserId,
                    'type' => $b['type'],
                    'notes' => $b['notes'],
                    'parent_notified' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function seedFinanceAndReconciliation($branches, array $studentsByCode): void
    {
        $now = now();
        $accountantId = DB::table('users')->where('email', 'accountant@madar.edu')->value('id');

        $invoicesData = [
            ['inv' => 'INV-2026-1001', 'student' => 'STU-26-1001', 'gross' => 1430000, 'discount' => 0, 'paid' => 1430000, 'status' => 'paid', 'channel' => 'bankak', 'ref' => 'BNK-2026-8801', 'rcp' => 'RCP-2026-1001'],
            ['inv' => 'INV-2026-1002', 'student' => 'STU-26-1002', 'gross' => 1215000, 'discount' => 182250, 'paid' => 600000, 'status' => 'partial', 'channel' => 'bankak', 'ref' => 'BNK-2026-8802', 'rcp' => 'RCP-2026-1002'],
            ['inv' => 'INV-2026-1003', 'student' => 'STU-26-1003', 'gross' => 970000, 'discount' => 0, 'paid' => 0, 'status' => 'unpaid', 'channel' => null, 'ref' => null, 'rcp' => null],
            ['inv' => 'INV-2026-2001', 'student' => 'STU-26-2001', 'gross' => 1100000, 'discount' => 0, 'paid' => 550000, 'status' => 'partial', 'channel' => 'cash', 'ref' => 'CSH-2026-2001', 'rcp' => 'RCP-2026-2001'],
            ['inv' => 'INV-2026-3001', 'student' => 'STU-26-3001', 'gross' => 41000, 'discount' => 0, 'paid' => 41000, 'status' => 'paid', 'channel' => 'bank_transfer', 'ref' => 'CIB-2026-3001', 'rcp' => 'RCP-2026-3001'],
            ['inv' => 'INV-2026-4001', 'student' => 'STU-26-4001', 'gross' => 22500, 'discount' => 0, 'paid' => 22500, 'status' => 'paid', 'channel' => 'bank_transfer', 'ref' => 'RJHI-2026-4001', 'rcp' => 'RCP-2026-4001'],
        ];

        $invoiceIds = [];
        $paymentIds = [];

        foreach ($invoicesData as $inv) {
            if (!isset($studentsByCode[$inv['student']])) {
                continue;
            }
            $student = $studentsByCode[$inv['student']];
            $branchCurrency = DB::table('branches')->where('id', $student->branch_id)->value('currency_code') ?? 'SDG';
            $net = $inv['gross'] - $inv['discount'];

            DB::table('invoices')->updateOrInsert(
                ['invoice_number' => $inv['inv']],
                [
                    'branch_id' => $student->branch_id,
                    'student_id' => $student->id,
                    'academic_year' => self::ACADEMIC_YEAR,
                    'gross_amount' => $inv['gross'],
                    'discount_amount' => $inv['discount'],
                    'net_amount' => $net,
                    'paid_amount' => $inv['paid'],
                    'currency_code' => $branchCurrency,
                    'status' => $inv['status'],
                    'due_date' => $now->copy()->addDays(30)->toDateString(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $invoiceId = DB::table('invoices')->where('invoice_number', $inv['inv'])->value('id');
            $invoiceIds[$inv['inv']] = $invoiceId;

            if ($inv['paid'] > 0 && $inv['rcp']) {
                DB::table('payments')->updateOrInsert(
                    ['receipt_number' => $inv['rcp']],
                    [
                        'branch_id' => $student->branch_id,
                        'invoice_id' => $invoiceId,
                        'amount' => $inv['paid'],
                        'payment_channel' => $inv['channel'],
                        'reference_no' => $inv['ref'],
                        'paid_at' => $now->copy()->subDays(2),
                        'notes' => 'سداد رسوم العام الدراسي ' . self::ACADEMIC_YEAR,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
                $paymentIds[$inv['inv']] = DB::table('payments')->where('receipt_number', $inv['rcp'])->value('id');
            }
        }

        // Payment Notices (one approved, one pending for accountant review)
        if (isset($invoiceIds['INV-2026-1001'], $studentsByCode['STU-26-1001'])) {
            $s = $studentsByCode['STU-26-1001'];
            DB::table('payment_notices')->updateOrInsert(
                ['reference_no' => 'BNK-2026-8801'],
                [
                    'branch_id' => $s->branch_id,
                    'invoice_id' => $invoiceIds['INV-2026-1001'],
                    'guardian_id' => $s->guardian_id,
                    'amount' => 1430000,
                    'bank_name' => 'بنك الخرطوم - بنكك',
                    'receipt_image_path' => null,
                    'status' => 'approved',
                    'reviewed_by' => $accountantId,
                    'reviewed_at' => $now->copy()->subDay(),
                    'review_notes' => 'تمت المطابقة مع كشف بنك الخرطوم',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        if (isset($invoiceIds['INV-2026-1002'], $studentsByCode['STU-26-1002'])) {
            $s = $studentsByCode['STU-26-1002'];
            DB::table('payment_notices')->updateOrInsert(
                ['reference_no' => 'BNK-2026-9915'],
                [
                    'branch_id' => $s->branch_id,
                    'invoice_id' => $invoiceIds['INV-2026-1002'],
                    'guardian_id' => $s->guardian_id,
                    'amount' => 432750,
                    'bank_name' => 'بنك الخرطوم - بنكك',
                    'receipt_image_path' => null,
                    'status' => 'pending',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'review_notes' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // Bank Statements for Reconciliation (matched + unmatched)
        if (isset($branches['KRT-01'])) {
            $krtId = $branches['KRT-01']->id;
            DB::table('bank_statements')->updateOrInsert(
                ['branch_id' => $krtId, 'reference_no' => 'BNK-2026-8801'],
                [
                    'bank_name' => 'بنك الخرطوم - بنكك',
                    'amount' => 1430000,
                    'transaction_date' => $now->copy()->subDays(2)->toDateString(),
                    'matched_payment_id' => $paymentIds['INV-2026-1001'] ?? null,
                    'match_status' => 'matched',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            DB::table('bank_statements')->updateOrInsert(
                ['branch_id' => $krtId, 'reference_no' => 'BNK-2026-9915'],
                [
                    'bank_name' => 'بنك الخرطوم - بنكك',
                    'amount' => 432750,
                    'transaction_date' => $now->toDateString(),
                    'matched_payment_id' => null,
                    'match_status' => 'unmatched',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
        app(\App\Services\StaffRoles::class)->syncFromPrimaryRole(true);
    }
}
