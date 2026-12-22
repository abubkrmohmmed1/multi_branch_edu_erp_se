<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use App\Services\Admissions\GuardianDirectory;
use App\Services\Academics\Enrollment;
use App\Services\Admissions\SiblingPresence;
use App\Services\Admissions\StudentRegistration;
use App\Services\Admissions\StudentIdentity;
use App\Services\SiblingMatchingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class StudentAdmissionController extends Controller
{
    use EnforcesBranchIsolation;

    public function __construct(private readonly SiblingMatchingService $matchingService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $query = DB::table('students')
            ->leftJoin('guardians', 'students.guardian_id', '=', 'guardians.id')
            ->leftJoin('branches', 'students.branch_id', '=', 'branches.id')
            ->leftJoin('users as student_user', 'student_user.student_id', '=', 'students.id')
            ->leftJoin('users as guardian_user', 'guardian_user.guardian_id', '=', 'students.guardian_id')
            ->select(
                'students.*',
                'guardians.national_id as guardian_national_id',
                'guardians.full_name as guardian_name',
                'branches.name as branch_name',
                'student_user.email as student_portal_email',
                'guardian_user.email as guardian_portal_email'
            );

        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            $query->where('students.branch_id', (int) $erpUser['branch_id']);
        } elseif ($request->filled('branch_id')) {
            $query->where('students.branch_id', (int) $request->input('branch_id'));
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 100);
        $paginated = $query->orderByDesc('students.id')->paginate($perPage);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    public function grades(Request $request): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id']]);
        $branch = (int) $input['branch_id'];
        $this->admissionsActor($request);
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        abort_unless(DB::table('branches')->where(['id' => $branch, 'is_active' => true])->exists(), 422, 'اختر فرعاً نشطاً للتسجيل.');

        return response()->json(['data' => DB::table('grade_levels')->where(['branch_id' => $branch, 'is_active' => true])
            ->orderBy('sort_order')->orderBy('name')->pluck('name')])->header('Cache-Control', 'no-store');
    }

    public function guardianSearch(Request $request, GuardianDirectory $directory): JsonResponse
    {
        $request->attributes->set('audit_logged', true); // Never persist raw autocomplete inputs.
        $input = $request->validate(StudentRegistration::searchRules());
        if ($deny = $this->assertBranchAccess($request, (int) $input['branch_id'])) {
            return $deny;
        }
        $actor = $this->admissionsActor($request);
        return response()->json(['data' => $directory->lookup($input['kind'], $input['query'], $input['country'] ?? 'SD', $actor, (int) $input['branch_id'])])->header('Cache-Control', 'no-store');
    }

    public function siblingPreview(Request $request, GuardianDirectory $directory, SiblingPresence $siblings): JsonResponse
    {
        $request->attributes->set('audit_logged', true);
        $input = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id'], 'token' => ['required', 'string', 'max:1200'], 'relationship' => ['required', 'in:father,mother']]);
        $branch = (int) $input['branch_id'];
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $guardian = $directory->selected($input['token'], $this->admissionsActor($request), $branch);
        return response()->json(['has_siblings' => $siblings->forSelection($guardian, $input['relationship'])])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, GuardianDirectory $directory, StudentRegistration $registration): JsonResponse
    {
        $request->attributes->set('audit_logged', true); // Each write below records a redacted domain audit row.
        $actor = $this->admissionsActor($request);
        if ($request->has('parents')) {
            $input = $request->validate(StudentRegistration::rules());
            if ($deny = $this->assertBranchAccess($request, (int) $input['branch_id'])) {
                return $deny;
            }
            $result = $registration->register($input, $actor);
            return response()->json($result, $result['created'] ? 201 : 200);
        }
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'student_national_id' => ['nullable', 'string', 'min:6', 'max:32'],
            'full_name' => ['required', 'string', 'min:4', 'max:180'],
            'grade_level' => ['required', 'string', 'max:80'],
            'guardian_national_id' => ['required', 'string', 'min:6', 'max:32'],
            'guardian_name' => ['required', 'string', 'min:3', 'max:180'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:150'],
            'student_email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'create_portal_accounts' => ['nullable', 'boolean'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        if ($quotaError = PermissionCatalog::checkStudentQuotaError()) {
            return response()->json(['message' => $quotaError], 403);
        }

        $createAccounts = array_key_exists('create_portal_accounts', $validated)
            ? (bool) $validated['create_portal_accounts']
            : true;

        $academicCode = 'STU-'.now()->format('y').'-'.strtoupper(Str::random(12));

        $result = $directory->locked(function () use ($validated, $academicCode, $createAccounts, $actor) {
            $nationalId = StudentIdentity::checked($validated['student_national_id'] ?? null);
            $match = $this->matchingService->matchOrCreateGuardian(
                $validated['full_name'],
                $validated['guardian_national_id'],
                $validated['guardian_name'],
                $validated['guardian_phone'] ?? null
            );

            $studentId = DB::table('students')->insertGetId([
                'branch_id' => $validated['branch_id'],
                'guardian_id' => $match['guardian_id'],
                'academic_code' => $academicCode,
                'student_national_id' => $nationalId,
                'national_id_lookup' => $nationalId,
                'full_name' => $validated['full_name'],
                'grade_level' => $validated['grade_level'],
                'sibling_match_status' => $match['status'],
                'sibling_discount_percent' => $match['discount_percent'],
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('student_guardian_links')->insert(['student_id' => $studentId, 'guardian_id' => $match['guardian_id'], 'relationship' => 'legacy', 'verified' => false, 'created_at' => now(), 'updated_at' => now()]);
            $portalAccounts = null;
            if ($createAccounts) {
                $portalAccounts = $this->ensurePortalAccounts(
                    branchId: (int) $validated['branch_id'],
                    guardianId: (int) $match['guardian_id'],
                    guardianName: $validated['guardian_name'],
                    guardianNationalId: $validated['guardian_national_id'],
                    guardianEmailInput: $validated['guardian_email'] ?? null,
                    studentId: $studentId,
                    studentName: $validated['full_name'],
                    academicCode: $academicCode,
                    studentEmailInput: $validated['student_email'] ?? null
                );
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'student_admitted_with_national_id_match',
                'user_id' => $actor,
                'entity_type' => 'student',
                'entity_id' => $studentId,
                'payload' => json_encode(['status' => $match['status'], 'guardian_id' => $match['guardian_id']], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'student_id' => $studentId,
                'match' => $match,
                'portal_accounts' => $portalAccounts,
            ];
        });

        return response()->json([
            'student_id' => $result['student_id'],
            'academic_code' => $academicCode,
            'sibling_match' => $result['match'],
            'portal_accounts' => $result['portal_accounts'],
        ], 201);
    }

    private function admissionsActor(Request $request): int
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor && ($actor['branch_id'] !== null || $actor['role'] === 'super_admin'), 403);
        return (int) $actor['id'];
    }

    public function resetPortalAccounts(Request $request, int $id, GuardianDirectory $directory): JsonResponse
    {
        return $directory->locked(function () use ($request, $id) {
            $student = DB::table('students')->where('id', $id)->first();
            if (!$student) {
                return response()->json(['message' => 'الطالب غير موجود.'], 404);
            }
            if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
                return $deny;
            }

            $guardian = DB::table('guardians')->where('id', $student->guardian_id)->first();
            if (! $guardian) {
                $accounts = ['guardian' => null, 'student' => $this->ensureStudentAccount(
                    (int) $student->branch_id, (int) $student->id, $student->full_name, $student->academic_code, null, $request->boolean('reset_passwords', true),
                )];
                return response()->json(['student_id' => $student->id, 'portal_accounts' => $accounts,
                    'message' => 'تم تجهيز حساب الطالب فقط. اختيار الأب أو الأم لا يفتح حساب ولي أمر.']);
            }
            $accounts = $this->ensurePortalAccounts(
                branchId: (int) $student->branch_id,
                guardianId: (int) $student->guardian_id,
                guardianName: $guardian?->full_name ?? 'ولي الأمر',
                guardianNationalId: $guardian?->national_id ?? (string) $student->guardian_id,
                guardianEmailInput: null,
                studentId: (int) $student->id,
                studentName: $student->full_name,
                academicCode: $student->academic_code,
                studentEmailInput: null,
                resetExistingPasswords: $request->boolean('reset_passwords', true)
            );

            return response()->json([
                'student_id' => $student->id,
                'portal_accounts' => $accounts,
                'message' => 'تم تجهيز حسابات الدخول لبوابة ولي الأمر والطالب بنجاح.',
            ]);
        });
    }

    public function transferDestinations(Request $request, int $id): JsonResponse
    {
        $student = DB::table('students')->where('id', $id)->first(['id', 'branch_id', 'full_name', 'academic_code']);
        if (! $student) {
            abort(404, 'الطالب غير موجود.');
        }
        $source = (int) $student->branch_id;
        if ($deny = $this->assertBranchAccess($request, $source)) {
            return $deny;
        }
        $requiresEnrollment = $this->hasOpenPlacement($id);

        return response()->json([
            'student_id' => $id,
            'full_name' => $student->full_name,
            'academic_code' => $student->academic_code,
            'source' => DB::table('branches')->where('id', $source)->first(['id', 'name']),
            'requires_enrollment' => $requiresEnrollment,
            'destinations' => $requiresEnrollment ? [] : DB::table('branches')->where('is_active', true)
                ->where('id', '!=', $source)->orderBy('name')->get(['id', 'name']),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function hasOpenPlacement(int $student): bool
    {
        return DB::table('academic_enrollments as e')->join('academic_placements as p', 'p.enrollment_id', '=', 'e.id')
            ->where('e.student_id', $student)->whereIn('p.state', ['current', 'planned'])->exists();
    }

    /**
     * Transfer a student between branches while preserving academic & financial balance.
     */
    public function transfer(Request $request, int $id): JsonResponse
    {
        $student = DB::table('students')->where('id', $id)->first();
        if (!$student) {
            return response()->json(['message' => 'الطالب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'target_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'expected_source_branch_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'grade_level' => ['nullable', 'string', 'max:80'],
        ]);

        $targetBranchId = (int) $validated['target_branch_id'];
        if ($targetBranchId === (int) $student->branch_id) {
            return response()->json(['message' => 'الطالب مسجل بالفعل في هذا الفرع.'], 422);
        }

        $fromBranchId = (int) $student->branch_id;
        if (isset($validated['expected_source_branch_id']) && (int) $validated['expected_source_branch_id'] !== $fromBranchId) {
            return response()->json(['message' => 'فرع الطالب اتغيّر. راجع ملفه أولاً.'], 409);
        }
        app(Enrollment::class)->atomic(function () use ($student, $targetBranchId, $validated) {
            $currentBranch = DB::table('students')->where('id', $student->id)->value('branch_id');
            abort_unless((int) $currentBranch === (int) $student->branch_id, 409, 'فرع الطالب اتغيّر. راجع ملفه أولاً.');
            if (! DB::table('branches')->where(['id' => $targetBranchId, 'is_active' => true])->exists()) {
                app(Enrollment::class)->fail('الفرع الجديد ما نشط. اختار فرع نشط.');
            }
            if ($this->hasOpenPlacement((int) $student->id)) {
                app(Enrollment::class)->fail('الطالب عنده قيد سنوي. انقله من شاشة القيد والفصول عشان يفضل تاريخه محفوظ.');
            }
            DB::table('students')->where('id', $student->id)->update([
                'branch_id' => $targetBranchId,
                'grade_level' => $validated['grade_level'] ?? $student->grade_level,
                'status' => 'active',
                'updated_at' => now(),
            ]);

            DB::table('users')->where('student_id', $student->id)->update([
                'branch_id' => $targetBranchId,
                'updated_at' => now(),
            ]);
        });

        DB::table('audit_logs')->insert([
            'branch_id' => $targetBranchId,
            'action' => 'student_transferred_between_branches',
            'entity_type' => 'student',
            'entity_id' => $student->id,
            'payload' => json_encode([
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $targetBranchId,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json([
            'student_id' => $student->id,
            'from_branch_id' => $fromBranchId,
            'to_branch_id' => $targetBranchId,
            'message' => 'تم نقل ملف الطالب الأكاديمي والمالي إلى الفرع الجديد بنجاح.',
        ]);
    }

    private function ensurePortalAccounts(
        int $branchId,
        int $guardianId,
        string $guardianName,
        string $guardianNationalId,
        ?string $guardianEmailInput,
        int $studentId,
        string $studentName,
        string $academicCode,
        ?string $studentEmailInput,
        bool $resetExistingPasswords = false
    ): array {
        // Reuse existing guardian portal user so all siblings share one guardian login
        $existingGuardianUser = DB::table('users')->where('guardian_id', $guardianId)->first();
        if ($existingGuardianUser) {
            $guardianAccount = [
                'email' => $existingGuardianUser->email,
                'existing' => true,
            ];
            if ($resetExistingPasswords) {
                $gPass = Str::upper(Str::random(4)) . random_int(1000, 9999);
                DB::table('users')->where('id', $existingGuardianUser->id)->update([
                    'password' => Hash::make($gPass),
                    'must_change_password' => true,
                    'updated_at' => now(),
                ]);
                DB::table('api_tokens')->where('user_id', $existingGuardianUser->id)->delete();
                $guardianAccount['temporary_password'] = $gPass;
            }
        } else {
            $baseGuardianSlug = preg_replace('/[^a-zA-Z0-9]/', '', $guardianNationalId) ?: (string) $guardianId;
            $gEmail = $guardianEmailInput ?: $this->uniqueEmail("g.{$baseGuardianSlug}@madar.local");
            $gPass = Str::upper(Str::random(4)) . random_int(1000, 9999);
            DB::table('users')->insert([
                'name' => $guardianName,
                'email' => $gEmail,
                'password' => Hash::make($gPass),
                'role' => 'guardian',
                'branch_id' => $branchId,
                'guardian_id' => $guardianId,
                'must_change_password' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $guardianAccount = [
                'email' => $gEmail,
                'temporary_password' => $gPass,
                'existing' => false,
            ];
        }

        return ['guardian' => $guardianAccount,
            'student' => $this->ensureStudentAccount($branchId, $studentId, $studentName, $academicCode, $studentEmailInput, $resetExistingPasswords)];
    }

    private function ensureStudentAccount(int $branchId, int $studentId, string $studentName, string $academicCode, ?string $studentEmailInput, bool $resetExistingPasswords): array
    {
        $existingStudentUser = DB::table('users')->where('student_id', $studentId)->first();
        if ($existingStudentUser) {
            $studentAccount = [
                'email' => $existingStudentUser->email,
                'existing' => true,
            ];
            if ($resetExistingPasswords) {
                $sPass = Str::upper(Str::random(4)) . random_int(1000, 9999);
                DB::table('users')->where('id', $existingStudentUser->id)->update([
                    'password' => Hash::make($sPass),
                    'must_change_password' => true,
                    'updated_at' => now(),
                ]);
                DB::table('api_tokens')->where('user_id', $existingStudentUser->id)->delete();
                $studentAccount['temporary_password'] = $sPass;
            }
        } else {
            $sEmail = $studentEmailInput ?: $this->uniqueEmail(strtolower($academicCode) . '@madar.local');
            $sPass = Str::upper(Str::random(4)) . random_int(1000, 9999);
            DB::table('users')->insert([
                'name' => $studentName,
                'email' => $sEmail,
                'password' => Hash::make($sPass),
                'role' => 'student',
                'branch_id' => $branchId,
                'student_id' => $studentId,
                'must_change_password' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $studentAccount = [
                'email' => $sEmail,
                'temporary_password' => $sPass,
                'existing' => false,
            ];
        }

        return $studentAccount;
    }

    private function uniqueEmail(string $candidate): string
    {
        if (!DB::table('users')->where('email', $candidate)->exists()) {
            return $candidate;
        }
        [$local, $domain] = explode('@', $candidate, 2);
        return "{$local}." . random_int(100, 999) . "@{$domain}";
    }
}
