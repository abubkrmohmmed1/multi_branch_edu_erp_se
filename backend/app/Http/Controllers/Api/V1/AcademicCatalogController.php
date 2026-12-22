<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Academics\AcademicStages;
use App\Services\Academics\Enrollment;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademicCatalogController extends Controller
{
    use EnforcesBranchIsolation;

    public const STANDARD_GRADES = [
        ['name' => 'الروضة / التمهيدي', 'stage' => 'رياض الأطفال', 'sort_order' => 1],
        ['name' => 'الأول الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 2],
        ['name' => 'الثاني الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 3],
        ['name' => 'الثالث الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 4],
        ['name' => 'الرابع الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 5],
        ['name' => 'الخامس الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 6],
        ['name' => 'السادس الابتدائي', 'stage' => 'الابتدائية', 'sort_order' => 7],
        ['name' => 'الأول المتوسط', 'stage' => 'المتوسطة', 'sort_order' => 8],
        ['name' => 'الثاني المتوسط', 'stage' => 'المتوسطة', 'sort_order' => 9],
        ['name' => 'الثالث المتوسط', 'stage' => 'المتوسطة', 'sort_order' => 10],
        ['name' => 'الأول الثانوي', 'stage' => 'الثانوية', 'sort_order' => 11],
        ['name' => 'الثاني الثانوي', 'stage' => 'الثانوية', 'sort_order' => 12],
        ['name' => 'الثالث الثانوي', 'stage' => 'الثانوية', 'sort_order' => 13],
    ];

    /**
     * Unified branch-scoped lookup catalog for form dropdowns
     * (grades, courses/subjects, teachers/employees, students, fee structures, guardians).
     */
    public function catalog(Request $request): JsonResponse
    {
        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId === null && $request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
        }
        if ($branchId !== null) {
            if ($deny = $this->assertBranchAccess($request, $branchId)) {
                return $deny;
            }
        }

        $gradesQuery = DB::table('grade_levels')->where('is_active', true)->orderBy('sort_order')->orderBy('name');
        $coursesQuery = DB::table('courses')->orderBy('subject_name');
        $employeesQuery = DB::table('employees')->where('status', 'active')->orderBy('full_name');
        $studentsQuery = DB::table('students')->where('status', 'active')->orderBy('full_name');
        $feesQuery = DB::table('fee_structures')->orderBy('grade_level');

        if ($branchId !== null) {
            $gradesQuery->where('branch_id', $branchId);
            $coursesQuery->where('branch_id', $branchId);
            $employeesQuery->where('branch_id', $branchId);
            $studentsQuery->where('branch_id', $branchId);
            $feesQuery->where('branch_id', $branchId);
        }

        $grades = $gradesQuery->get(['id', 'branch_id', 'name', 'stage', 'sort_order']);

        // Include any legacy distinct grade names from fee_structures/courses not yet in grade_levels
        $gradeNames = $grades->pluck('name')->all();
        $extraGrades = collect()
            ->merge((clone $feesQuery)->pluck('grade_level'))
            ->merge((clone $coursesQuery)->pluck('grade_level'))
            ->filter(fn ($g) => is_string($g) && trim($g) !== '' && !in_array(trim($g), $gradeNames, true))
            ->unique()
            ->values()
            ->map(fn ($g) => [
                'id' => null,
                'branch_id' => $branchId,
                'name' => trim($g),
                'stage' => 'مرتبط',
                'sort_order' => 99,
            ]);

        $mergedGrades = $grades->concat($extraGrades)->values();

        $courses = $coursesQuery->get(['id', 'branch_id', 'grade_level', 'subject_name', 'teacher_name']);
        $employees = $employeesQuery->get(['id', 'branch_id', 'employee_code', 'full_name', 'job_title', 'role_code']);

        // Teachers prioritized first (teacher / academic_supervisor / empty job match), followed by other staff
        $teachers = $employees->sortBy(function ($e) {
            return in_array($e->role_code, ['teacher', 'academic_supervisor'], true) ? 0 : 1;
        })->values();

        $students = $studentsQuery->get(['id', 'branch_id', 'academic_code', 'full_name', 'grade_level', 'sibling_discount_percent']);
        $feeStructures = $feesQuery->get(['id', 'branch_id', 'grade_level', 'academic_year', 'tuition_amount', 'transport_fee', 'sibling_discount_percent', 'currency_code']);

        $erpUser = $request->attributes->get('erp_user');
        $perms = (array) ($erpUser['permissions'] ?? []);
        $canViewGuardianPii = in_array('students.view', $perms, true) || in_array('students.admit', $perms, true);
        $guardianCols = $canViewGuardianPii
            ? ['guardians.id', 'guardians.national_id', 'guardians.full_name', 'guardians.phone']
            : ['guardians.id', 'guardians.full_name'];

        $guardiansQuery = DB::table('guardians');
        if ($branchId !== null) {
            $guardiansQuery
                ->join('students', 'students.guardian_id', '=', 'guardians.id')
                ->where('students.branch_id', $branchId)
                ->distinct();
        }
        $guardians = $guardiansQuery
            ->orderByDesc('guardians.id')
            ->limit(200)
            ->get($guardianCols);

        return response()->json([
            'branch_id' => $branchId,
            'grades' => $mergedGrades,
            'courses' => $courses,
            'subjects' => $courses->pluck('subject_name')->unique()->values(),
            'teachers' => $teachers,
            'students' => $students,
            'fee_structures' => $feeStructures,
            'guardians' => $guardians,
        ]);
    }

    public function storeGrade(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'stage' => ['nullable', 'string', 'max:60'],
            'sort_order' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $name = trim($validated['name']);
        $exists = DB::table('grade_levels')
            ->where('branch_id', $validated['branch_id'])
            ->where('name', $name)
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'هذا الصف مسجل بالفعل في هذا الفرع.'], 422);
        }

        $nextOrder = (int) (DB::table('grade_levels')->where('branch_id', $validated['branch_id'])->max('sort_order') ?? 0) + 1;

        $stage = trim((string) ($validated['stage'] ?? 'عام')) ?: 'عام';
        $id = DB::transaction(fn () => DB::table('grade_levels')->insertGetId([
            'branch_id' => $validated['branch_id'],
            'name' => $name,
            'stage' => $stage,
            'academic_stage_id' => app(AcademicStages::class)->existingStageId($stage),
            'sort_order' => $validated['sort_order'] ?? $nextOrder,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        return response()->json([
            'id' => $id,
            'branch_id' => (int) $validated['branch_id'],
            'name' => $name,
            'stage' => $stage,
            'message' => 'تمت إضافة الصف الدراسي بنجاح.',
        ], 201);
    }

    public function seedStandardGrades(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $added = 0;
        foreach (self::STANDARD_GRADES as $g) {
            $inserted = DB::table('grade_levels')->insertOrIgnore([
                'branch_id' => $validated['branch_id'],
                'name' => $g['name'],
                'stage' => $g['stage'],
                'academic_stage_id' => app(AcademicStages::class)->existingStageId($g['stage']),
                'sort_order' => $g['sort_order'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $added += $inserted;
        }

        return response()->json([
            'added_count' => $added,
            'message' => $added > 0 ? "تمت إضافة {$added} صفاً دراسياً قياسياً بنجاح." : 'جميع الصفوف القياسية مضافة مسبقاً.',
        ], 201);
    }

    public function deleteGrade(Request $request, int $id): JsonResponse
    {
        $grade = DB::table('grade_levels')->where('id', $id)->first();
        if (!$grade) {
            return response()->json(['message' => 'الصف غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $grade->branch_id)) {
            return $deny;
        }

        return app(Enrollment::class)->atomic(function () use ($id) {
            if (DB::table('academic_sections')->where('grade_id', $id)->exists() || DB::table('academic_grade_subjects')->where('grade_id', $id)->exists()) {
                return response()->json(['message' => 'الصف مرتبط بقيد أكاديمي أو مواد. لا يمكن حذفه.'], 422);
            }

            DB::table('grade_levels')->where('id', $id)->delete();
            return response()->json(['message' => 'تم حذف الصف الدراسي بنجاح.']);
        });
    }

    public function storeSubject(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'grade_level' => ['required', 'string', 'max:80'],
            'subject_name' => ['required', 'string', 'max:120'],
            'teacher_name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'color_token' => ['nullable', 'in:finance,academic,hr,inventory'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $exists = DB::table('courses')
            ->where('branch_id', $validated['branch_id'])
            ->where('grade_level', trim($validated['grade_level']))
            ->where('subject_name', trim($validated['subject_name']))
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'هذه المادة مسجلة بالفعل لهذا الصف في هذا الفرع.'], 422);
        }

        $id = DB::table('courses')->insertGetId([
            'branch_id' => $validated['branch_id'],
            'grade_level' => trim($validated['grade_level']),
            'subject_name' => trim($validated['subject_name']),
            'teacher_name' => trim($validated['teacher_name']),
            'description' => $validated['description'] ?? null,
            'color_token' => $validated['color_token'] ?? 'academic',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'message' => 'تمت إضافة المادة الدراسية بنجاح.',
            ...$validated,
        ], 201);
    }
}
