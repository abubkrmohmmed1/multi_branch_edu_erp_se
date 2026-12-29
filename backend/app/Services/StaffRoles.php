<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأدوار المسمّاة لكل فرع: الموظف ممكن يحمل أكتر من دور، وكل إسناد صريح
 * ومسجّل في سجل التدقيق. عمود users.role فضل زي ما هو كدور أساسي للشاشات القديمة.
 */
class StaffRoles
{
    /** الأدوار الأساسية اللي لازم يكون ليها شخص مسمّى في كل فرع. */
    public const CORE_ROLES = [
        'branch_director' => 'مدير الفرع',
        'exam_office' => 'مكتب الامتحانات',
        'academic_supervisor' => 'المشرف الأكاديمي',
        'teacher' => 'المعلم',
        'finance_manager' => 'المدير المالي',
    ];

    public const SCOPE_TYPES = [
        'branch' => 'الفرع بالكامل',
        'stage' => 'مرحلة',
        'grade' => 'صف',
    ];

    /** نطاق المرحلة أو الصف متاح للأدوار المالية بس. */
    public const SCOPED_ROLES = ['accountant', 'finance_manager'];

    /** صلاحيات بتتفتح تلقائياً مع إسناد مكتب الامتحانات في فرع. */
    public const EXAM_OFFICE_PERMISSIONS = ['students.view', 'exams.print', 'exams.results_publish', 'reports.view'];

    /** @return array<int, object> */
    public function activeForUser(int $userId, ?int $branchId = null): array
    {
        return DB::table('staff_role_assignments as a')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->where('a.user_id', $userId)
            ->whereNull('a.revoked_at')
            ->when($branchId !== null, fn ($q) => $q->where('a.branch_id', $branchId))
            ->orderBy('a.id')
            ->get(['a.*', 'b.name as branch_name'])
            ->all();
    }

    /** @return string[] */
    public function rolesForUser(int $userId): array
    {
        return Cache::remember('staff_roles_user_' . $userId, 120, function () use ($userId) {
            return DB::table('staff_role_assignments')
                ->where('user_id', $userId)
                ->whereNull('revoked_at')
                ->orderBy('id')
                ->pluck('role_code')
                ->unique()
                ->values()
                ->all();
        });
    }

    /** @return array<string, string> الأدوار اللي يقدر الحساب يبدّل بينها: كود => اسم. */
    public function switchableRoles(object $user): array
    {
        $codes = array_values(array_unique(array_filter(array_merge(
            [(string) ($user->role ?? '')],
            $this->rolesForUser((int) $user->id)
        ))));
        $names = $codes === [] ? collect() : DB::table('erp_roles')->whereIn('code', $codes)->pluck('display_name_ar', 'code');
        $roles = [];
        foreach ($codes as $code) {
            $roles[$code] = (string) ($names[$code] ?? $code);
        }

        return $roles;
    }

    /** الدور الشغّال حالياً: المطلوب لو الحساب بيملكه، وإلا الدور الأساسي، وإلا أول دور مسند. */
    public function activeRole(object $user, ?string $requested): string
    {
        $held = array_keys($this->switchableRoles($user));
        $requested = $requested !== null ? trim($requested) : '';
        if ($requested !== '' && in_array($requested, $held, true)) {
            return $requested;
        }
        $primary = (string) ($user->role ?? '');
        if (in_array($primary, $held, true)) {
            return $primary;
        }

        return $held[0] ?? $primary;
    }

    /** @return string[] */
    public function permissionsForUser(object $user): array
    {
        $codes = array_merge([(string) ($user->role ?? '')], $this->rolesForUser((int) $user->id));
        $permissions = [];
        foreach (array_unique(array_filter($codes)) as $code) {
            $permissions = array_merge($permissions, PermissionCatalog::permissionsForRole($code));
        }

        return array_values(array_unique($permissions));
    }

    /**
     * إسناد مسمّى لكل موظف عنده دور أساسي وما اتسجل له إسناد قبل كده.
     * مش بيرجّع الإسناد المسحوب: لو اتسحب، بيفضل مسحوب لحد ما حد يسنده من جديد.
     */
    public function syncFromPrimaryRole(bool $force = false): void
    {
        if (! $force && ! Cache::add('staff_roles_sync_lock', 1, 600)) {
            return;
        }

        $roleScopes = DB::table('erp_roles')->pluck('scope', 'code');
        DB::table('users')
            ->select(['id', 'role', 'branch_id'])
            ->whereNotIn('role', ['student', 'guardian'])
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($roleScopes) {
                foreach ($users as $user) {
                    $code = (string) $user->role;
                    if ($code === '' || ($roleScopes[$code] ?? 'portal') === 'portal') {
                        continue;
                    }
                    $handled = DB::table('staff_role_assignments')
                        ->where('user_id', $user->id)
                        ->where('role_code', $code)
                        ->exists();
                    if ($handled) {
                        continue;
                    }
                    DB::table('staff_role_assignments')->insert([
                        'user_id' => $user->id,
                        'branch_id' => $roleScopes[$code] === 'global' ? null : $user->branch_id,
                        'role_code' => $code,
                        'scope_type' => 'branch',
                        'note' => 'إسناد تلقائي من الدور الأساسي.',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function hasRole(object $user, string $roleCode, ?int $branchId = null): bool
    {
        if ((string) ($user->role ?? '') === $roleCode) {
            return true;
        }
        foreach ($this->activeForUser((int) $user->id, $branchId) as $row) {
            if ($row->role_code === $roleCode) {
                return true;
            }
        }

        return false;
    }

    /** المدير العام في أي فرع، ومدير الفرع داخل فرعه وبأدوار غير إدارية. */
    public function canAssign(object $actor, ?int $branchId, string $roleCode): bool
    {
        $role = (string) ($actor->role ?? '');
        if ($role === 'super_admin') {
            return true;
        }
        if ($role === 'branch_director' && $branchId !== null && (int) $actor->branch_id === $branchId) {
            return ! in_array($roleCode, ['super_admin', 'branch_director'], true);
        }

        return false;
    }

    public function assign(
        Request $request,
        object $actor,
        int $userId,
        ?int $branchId,
        string $roleCode,
        string $scopeType = 'branch',
        array $scopeIds = [],
        ?string $note = null
    ): int {
        $role = DB::table('erp_roles')->where('code', $roleCode)->first();
        if (! $role || $role->scope === 'portal') {
            throw ValidationException::withMessages(['role_code' => 'الدور الوظيفي غير معروف أو أنه دور بوابة.']);
        }
        if (! array_key_exists($scopeType, self::SCOPE_TYPES)) {
            throw ValidationException::withMessages(['scope_type' => 'نطاق العمل غير معروف.']);
        }
        if ($role->scope === 'global') {
            $branchId = null;
            $scopeType = 'branch';
            $scopeIds = [];
        } elseif ($branchId === null) {
            throw ValidationException::withMessages(['branch_id' => 'اختار الفرع اللي حيتسند فيه الدور.']);
        }
        if (! $this->canAssign($actor, $branchId, $roleCode)) {
            abort(403, 'الإسناد متاح للمدير العام أو مدير الفرع داخل فرعه.');
        }
        $target = DB::table('users')->where('id', $userId)->first();
        if (! $target) {
            throw ValidationException::withMessages(['user_id' => 'الموظف غير موجود.']);
        }
        if ($branchId !== null && $target->branch_id !== null && (int) $target->branch_id !== $branchId) {
            throw ValidationException::withMessages(['user_id' => 'الموظف مسجّل في فرع تاني. اسنده في فرعه أو غيّر فرعه أولاً.']);
        }
        if ($scopeType !== 'branch' && ! in_array($roleCode, self::SCOPED_ROLES, true)) {
            throw ValidationException::withMessages(['scope_type' => 'نطاق المرحلة أو الصف متاح للأدوار المالية بس.']);
        }
        $scopeIds = array_values(array_unique(array_map('intval', $scopeIds)));
        if ($scopeType !== 'branch' && $scopeIds === []) {
            throw ValidationException::withMessages(['scope_ids' => 'حدد المرحلة أو الصفوف المطلوبة.']);
        }

        $existing = DB::table('staff_role_assignments')
            ->where('user_id', $userId)
            ->where('role_code', $roleCode)
            ->where('scope_type', $scopeType)
            ->whereNull('revoked_at')
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
            ->first();

        if ($existing) {
            $assignmentId = (int) $existing->id;
        } else {
            $assignmentId = (int) DB::table('staff_role_assignments')->insertGetId([
                'user_id' => $userId,
                'branch_id' => $branchId,
                'role_code' => $roleCode,
                'scope_type' => $scopeType,
                'note' => $note,
                'assigned_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $column = $scopeType === 'stage' ? 'stage_id' : 'grade_id';
        foreach ($scopeIds as $scopeId) {
            $exists = DB::table('staff_role_assignment_scopes')
                ->where('assignment_id', $assignmentId)
                ->where($column, $scopeId)
                ->exists();
            if (! $exists) {
                DB::table('staff_role_assignment_scopes')->insert([
                    'assignment_id' => $assignmentId,
                    $column => $scopeId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        Cache::forget('staff_roles_user_' . $userId);
        AuditLogger::logAction($request, 'staff_role_assigned', 'user', $userId, [
            'assignment_id' => $assignmentId,
            'role_code' => $roleCode,
            'branch_id' => $branchId,
            'scope_type' => $scopeType,
            'scope_ids' => $scopeIds,
            'note' => $note,
        ], $branchId, [
            'id' => (int) $actor->id,
            'name' => (string) ($actor->name ?? ''),
            'role' => (string) ($actor->role ?? ''),
            'branch_id' => $actor->branch_id !== null ? (int) $actor->branch_id : null,
        ]);

        return $assignmentId;
    }

    public function revoke(Request $request, object $actor, int $assignmentId): void
    {
        $assignment = DB::table('staff_role_assignments')->where('id', $assignmentId)->first();
        if (! $assignment || $assignment->revoked_at !== null) {
            throw ValidationException::withMessages(['assignment' => 'الإسناد غير موجود أو مسحوب بالفعل.']);
        }
        if (! $this->canAssign($actor, $assignment->branch_id !== null ? (int) $assignment->branch_id : null, (string) $assignment->role_code)) {
            abort(403, 'سحب الإسناد متاح للمدير العام أو مدير الفرع داخل فرعه.');
        }

        DB::table('staff_role_assignments')->where('id', $assignmentId)->update([
            'revoked_at' => now(),
            'revoked_by' => (int) $actor->id,
            'updated_at' => now(),
        ]);
        Cache::forget('staff_roles_user_' . (int) $assignment->user_id);

        AuditLogger::logAction($request, 'staff_role_revoked', 'user', (int) $assignment->user_id, [
            'assignment_id' => $assignmentId,
            'role_code' => $assignment->role_code,
            'branch_id' => $assignment->branch_id,
        ], $assignment->branch_id !== null ? (int) $assignment->branch_id : null, [
            'id' => (int) $actor->id,
            'name' => (string) ($actor->name ?? ''),
            'role' => (string) ($actor->role ?? ''),
            'branch_id' => $actor->branch_id !== null ? (int) $actor->branch_id : null,
        ]);
    }

    /**
     * تغطية الأدوار الأساسية: مين مسمّى في كل فرع ومين ناقص.
     *
     * @return array<int, array{branch_id:int, branch_name:string, roles:array<string, array{label:string, holders:string[], missing:bool}>, missing:string[]}>
     */
    public function coverage(?int $branchId = null): array
    {
        $branches = DB::table('branches')
            ->when($branchId !== null, fn ($q) => $q->where('id', $branchId))
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name']);

        $rows = DB::table('staff_role_assignments as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereNull('a.revoked_at')
            ->when($branchId !== null, fn ($q) => $q->where(fn ($inner) => $inner->where('a.branch_id', $branchId)->orWhereNull('a.branch_id')))
            ->orderBy('u.name')
            ->get(['a.branch_id', 'a.role_code', 'u.name']);

        // الأدوار العامة مثل المدير المالي بتتغطى بإسناد واحد لكل المؤسسة.
        $roleScopes = DB::table('erp_roles')->pluck('scope', 'code');

        $coverage = [];
        foreach ($branches as $branch) {
            $roles = [];
            $missing = [];
            foreach (self::CORE_ROLES as $code => $label) {
                $holders = (($roleScopes[$code] ?? 'branch') === 'global'
                        ? $rows->whereNull('branch_id')
                        : $rows->where('branch_id', $branch->id))
                    ->where('role_code', $code)
                    ->pluck('name')
                    ->unique()
                    ->values()
                    ->all();
                $roles[$code] = ['label' => $label, 'holders' => $holders, 'missing' => $holders === []];
                if ($holders === []) {
                    $missing[] = $label;
                }
            }
            $coverage[] = [
                'branch_id' => (int) $branch->id,
                'branch_name' => (string) $branch->name,
                'roles' => $roles,
                'missing' => $missing,
            ];
        }

        return $coverage;
    }

    /** @return string[] أسماء الأدوار الأساسية اللي ما ليهاش شخص مسمّى في الفرع. */
    public function missingCoreRoles(?int $branchId): array
    {
        if ($branchId === null) {
            return [];
        }
        foreach ($this->coverage($branchId) as $row) {
            if ($row['branch_id'] === $branchId) {
                return $row['missing'];
            }
        }

        return [];
    }

    /** @return string[] أكواد الأدوار المسندة فعلياً في فرع. */
    public function roleCodesInBranch(int $branchId): array
    {
        return DB::table('staff_role_assignments')
            ->where('branch_id', $branchId)
            ->whereNull('revoked_at')
            ->distinct()
            ->pluck('role_code')
            ->all();
    }

    /** تغطية دور بشخص ما عندوش حساب: ينشئ حساب بدعوة ويسنده في نفس الخطوة. */
    public function createHolder(
        Request $request,
        object $actor,
        int $branchId,
        string $name,
        string $email,
        string $roleCode,
        string $scopeType = 'branch',
        array $scopeIds = [],
        ?string $note = null
    ): int {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (mb_strlen($name) < 3) {
            throw ValidationException::withMessages(['name' => 'اكتب اسم الشخص المسؤول عن الدور.']);
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'اكتب بريد صحيح للحساب الجديد.']);
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'في حساب بنفس البريد؛ اسنده من قائمة الموظفين.']);
        }
        if (! $this->canAssign($actor, $branchId, $roleCode)) {
            abort(403, 'الإسناد متاح للمدير العام أو مدير الفرع داخل فرعه.');
        }

        return DB::transaction(function () use ($request, $actor, $branchId, $name, $email, $roleCode, $scopeType, $scopeIds, $note) {
            [, , $invitation] = StaffCredentials::invitation();
            $userId = (int) DB::table('users')->insertGetId([
                'name' => $name,
                'email' => $email,
                'role' => $roleCode,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ] + $invitation);

            AuditLogger::logAction($request, 'staff_account_created_for_role', 'user', $userId, [
                'email' => $email,
                'role_code' => $roleCode,
                'branch_id' => $branchId,
            ], $branchId, [
                'id' => (int) $actor->id,
                'name' => (string) ($actor->name ?? ''),
                'role' => (string) ($actor->role ?? ''),
                'branch_id' => $actor->branch_id !== null ? (int) $actor->branch_id : null,
            ]);

            return $this->assign($request, $actor, $userId, $branchId, $roleCode, $scopeType, $scopeIds, $note ?? 'تغطية الدور بحساب جديد.');
        });
    }

    /**
     * نطاق عمل الدور للمستخدم في فرع: الفرع بالكامل، أو مراحل، أو صفوف.
     *
     * @return array{assignment_id:int, branch_id:?int, type:string, stage_ids:int[], grade_ids:int[]}|null
     */
    public function scopeFor(object $user, string $roleCode, ?int $branchId = null): ?array
    {
        foreach ($this->activeForUser((int) $user->id, $branchId) as $row) {
            if ($row->role_code !== $roleCode) {
                continue;
            }
            $scopes = DB::table('staff_role_assignment_scopes')->where('assignment_id', $row->id)->get();

            return [
                'assignment_id' => (int) $row->id,
                'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
                'type' => (string) $row->scope_type,
                'stage_ids' => $scopes->pluck('stage_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
                'grade_ids' => $scopes->pluck('grade_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
            ];
        }

        return null;
    }

    /**
     * الصفوف المسموحة لنطاق عمل معيّن. القائمة الفاضية معناها الفرع بالكامل.
     *
     * @param  array{type:string, stage_ids:int[], grade_ids:int[]}|null  $scope
     * @return int[]
     */
    public function gradeIdsForScope(?array $scope): array
    {
        if ($scope === null || ($scope['type'] ?? 'branch') === 'branch') {
            return [];
        }
        if (($scope['type'] ?? 'branch') === 'grade') {
            return $scope['grade_ids'] ?? [];
        }
        if (($scope['stage_ids'] ?? []) === []) {
            return [];
        }

        return DB::table('grade_levels')
            ->whereIn('academic_stage_id', $scope['stage_ids'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * النطاق المالي الشغّال: الدور المالي الشغّال بس هو اللي بيتقيد بنطاقه،
     * عشان الحساب اللي بيحمل دور تاني ما يتقيدش بنطاق إسناد مش شغّال.
     */
    public function financeScopeFor(object $user, ?string $activeRole = null): ?array
    {
        $role = trim((string) ($activeRole ?? ($user->role ?? '')));
        if (! in_array($role, self::SCOPED_ROLES, true)) {
            return null;
        }

        return $this->scopeFor($user, $role);
    }

    /**
     * أسماء صفوف النطاق، لأن students.grade_level نص مش مفتاح.
     * القائمة الفاضية معناها الفرع بالكامل.
     *
     * @param  array{type:string, stage_ids:int[], grade_ids:int[]}|null  $scope
     * @return string[]
     */
    public function gradeNamesForScope(?array $scope): array
    {
        $ids = $this->gradeIdsForScope($scope);
        if ($ids === []) {
            return [];
        }

        return DB::table('grade_levels')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->all();
    }
}
