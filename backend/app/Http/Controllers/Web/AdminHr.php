<?php

namespace App\Http\Controllers\Web;

use App\Services\AuditLogger;
use App\Services\Payroll\PayrollRunner;
use App\Services\PermissionCatalog;
use App\Services\StaffCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * شاشة الموارد البشرية في الويب: إضافة موظف وتعديله وإيقافه، تسجيل الحضور يدوياً،
 * وإنشاء مسير الرواتب. كل إجراء بيتحقق من صلاحية القسم ومن عزل الفرع قبل ما يكتب.
 */
trait AdminHr
{
    public function storeEmployee(Request $request): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }
        $this->requireHrPermission($request, $user, 'hr.manage', 'غير مصرح لك بإضافة موظفين.');

        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'full_name' => ['required', 'string', 'min:3', 'max:150'],
            'email' => ['nullable', 'email', 'max:150', 'required_if:create_login,1'],
            'job_title' => ['required', 'string', 'max:100'],
            'role_code' => ['nullable', 'string', 'required_if:create_login,1', Rule::exists('erp_roles', 'code')->whereNot('scope', 'portal')],
            'contract_type' => ['required', 'in:full_time,part_time,contract'],
            'basic_salary' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'currency_code' => ['required', 'string', 'size:3'],
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'create_login' => ['nullable', 'boolean'],
        ]);

        $branchId = (int) $validated['branch_id'];
        $this->assertBranchAccess($user, $branchId);

        $createLogin = (bool) ($validated['create_login'] ?? false);
        if ($createLogin && ($validated['role_code'] ?? '') === 'super_admin' && $user->role !== 'super_admin') {
            abort(403, 'غير مصرح لك بإنشاء حساب مدير عام.');
        }
        if ($createLogin && DB::table('users')->where('email', strtolower(trim((string) $validated['email'])))->exists()) {
            throw ValidationException::withMessages([
                'email' => 'في حساب دخول مسجل بنفس البريد. اختار بريداً تانياً للموظف أو اربط حساب موجود من شاشة الأدوار.',
            ]);
        }

        $code = $this->nextEmployeeCode();
        $invitationCode = null;

        $employeeId = DB::transaction(function () use ($validated, $branchId, $createLogin, $code, $user, &$invitationCode) {
            $employeeId = DB::table('employees')->insertGetId([
                'branch_id' => $branchId,
                'employee_code' => $code,
                'full_name' => trim((string) $validated['full_name']),
                'email' => $validated['email'] ?? null,
                'job_title' => trim((string) $validated['job_title']),
                'role_code' => $validated['role_code'] ?? null,
                'contract_type' => $validated['contract_type'],
                'basic_salary' => $validated['basic_salary'],
                'currency_code' => strtoupper((string) $validated['currency_code']),
                'hire_date' => $validated['hire_date'],
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($createLogin && ! empty($validated['email']) && ! empty($validated['role_code'])) {
                [$invitationCode, , $invitation] = StaffCredentials::invitation();
                DB::table('users')->insert([
                    'name' => trim((string) $validated['full_name']),
                    'email' => strtolower(trim((string) $validated['email'])),
                    'employee_id' => $employeeId,
                    'role' => $validated['role_code'],
                    'branch_id' => $branchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + $invitation);
            }

            return $employeeId;
        });

        AuditLogger::logAction($request, 'employee_created', 'employee', (int) $employeeId, [
            'employee_code' => $code,
            'full_name' => $validated['full_name'],
            'role_code' => $validated['role_code'] ?? null,
            'create_login' => $createLogin,
        ], $branchId, $this->hrActor($user));

        $message = 'تمت إضافة الموظف ' . trim((string) $validated['full_name']) . ' بكود ' . $code . '.';
        if ($invitationCode !== null) {
            $message .= ' حساب الدخول اتعمل. رمز الدعوة (بيتستخدم كلمة مرور أول مرة): ' . $invitationCode
                . ' — انسخه الآن، ما بيتعرض تاني.';
        }

        return redirect('/admin/hr')->with('status_msg', $message);
    }

    public function updateEmployee(Request $request, int $employee): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }
        $this->requireHrPermission($request, $user, 'hr.manage', 'غير مصرح لك بتعديل بيانات الموظفين.');

        $record = DB::table('employees')->where('id', $employee)->first();
        abort_if(! $record, 404);
        $this->assertBranchAccess($user, (int) $record->branch_id);

        $linkedUser = DB::table('users')->where('employee_id', $record->id)->first();
        $validated = $request->validate([
            'full_name' => ['required', 'string', 'min:3', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'job_title' => ['required', 'string', 'max:100'],
            'role_code' => ['nullable', 'string', Rule::exists('erp_roles', 'code')->whereNot('scope', 'portal')],
            'contract_type' => ['required', 'in:full_time,part_time,contract'],
            'basic_salary' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'currency_code' => ['required', 'string', 'size:3'],
            'hire_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $email = $validated['email'] !== null ? strtolower(trim((string) $validated['email'])) : null;
        if ($linkedUser && $email !== null && $email !== (string) $linkedUser->email) {
            $taken = DB::table('users')->where('email', $email)->where('id', '!=', $linkedUser->id)->exists();
            if ($taken) {
                throw ValidationException::withMessages(['email' => 'البريد مستخدم في حساب دخول آخر.']);
            }
        }

        DB::transaction(function () use ($record, $validated, $email, $linkedUser) {
            DB::table('employees')->where('id', $record->id)->update([
                'full_name' => trim((string) $validated['full_name']),
                'email' => $email,
                'job_title' => trim((string) $validated['job_title']),
                'role_code' => $validated['role_code'] ?? null,
                'contract_type' => $validated['contract_type'],
                'basic_salary' => $validated['basic_salary'],
                'currency_code' => strtoupper((string) $validated['currency_code']),
                'hire_date' => $validated['hire_date'],
                'updated_at' => now(),
            ]);

            if ($linkedUser && $email !== null && $email !== (string) $linkedUser->email) {
                DB::table('users')->where('id', $linkedUser->id)->update([
                    'email' => $email,
                    'updated_at' => now(),
                ]);
            }
        });

        AuditLogger::logAction($request, 'employee_updated', 'employee', (int) $record->id, [
            'employee_code' => $record->employee_code,
            'basic_salary' => $validated['basic_salary'],
            'role_code' => $validated['role_code'] ?? null,
        ], (int) $record->branch_id, $this->hrActor($user));

        return redirect('/admin/hr')->with('status_msg', 'تم حفظ بيانات الموظف ' . $record->full_name . '.');
    }

    public function setEmployeeStatus(Request $request, int $employee): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }
        $this->requireHrPermission($request, $user, 'hr.manage', 'غير مصرح لك بتغيير حالة الموظفين.');

        $record = DB::table('employees')->where('id', $employee)->first();
        abort_if(! $record, 404);
        $this->assertBranchAccess($user, (int) $record->branch_id);

        $validated = $request->validate([
            'status' => ['required', 'in:active,on_leave,terminated'],
        ]);

        DB::table('employees')->where('id', $record->id)->update([
            'status' => $validated['status'],
            'updated_at' => now(),
        ]);

        AuditLogger::logAction($request, 'employee_status_changed', 'employee', (int) $record->id, [
            'employee_code' => $record->employee_code,
            'from' => $record->status,
            'to' => $validated['status'],
        ], (int) $record->branch_id, $this->hrActor($user));

        $labels = ['active' => 'نشط', 'on_leave' => 'في إجازة', 'terminated' => 'منتهي'];

        return redirect('/admin/hr')->with('status_msg', 'حالة الموظف ' . $record->full_name . ' اتغيرت إلى ' . $labels[$validated['status']] . '.');
    }

    public function storeEmployeeAttendance(Request $request): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }
        $this->requireHrPermission($request, $user, 'hr.attendance', 'غير مصرح لك بتسجيل حضور الموظفين.');

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:present,absent,late,excused,on_leave'],
            'check_in_at' => ['nullable', 'date_format:H:i'],
            'check_out_at' => ['nullable', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $employee = DB::table('employees')->where('id', $validated['employee_id'])->first();
        abort_if(! $employee, 404);
        $this->assertBranchAccess($user, (int) $employee->branch_id);

        if (! empty($validated['check_in_at']) && ! empty($validated['check_out_at'])
            && $validated['check_out_at'] <= $validated['check_in_at']) {
            throw ValidationException::withMessages(['check_out_at' => 'وقت الخروج لازم يكون بعد وقت الدخول.']);
        }

        DB::table('employee_attendances')->updateOrInsert(
            [
                'employee_id' => $employee->id,
                'attendance_date' => $validated['attendance_date'],
            ],
            [
                'branch_id' => $employee->branch_id,
                'status' => $validated['status'],
                'method' => 'manual',
                'check_in_at' => $validated['check_in_at'] ?? null,
                'check_out_at' => $validated['check_out_at'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        AuditLogger::logAction($request, 'employee_attendance_recorded', 'employee_attendance', (int) $employee->id, [
            'employee_code' => $employee->employee_code,
            'attendance_date' => $validated['attendance_date'],
            'status' => $validated['status'],
        ], (int) $employee->branch_id, $this->hrActor($user));

        return redirect('/admin/hr')->with('status_msg', 'تم تسجيل حضور ' . $employee->full_name . ' بتاريخ ' . $validated['attendance_date'] . '.');
    }

    public function generatePayroll(Request $request, PayrollRunner $runner): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        if ($deny = $this->denyUnlessSection($request, $user, 'hr')) {
            return $deny;
        }
        $this->requireHrPermission($request, $user, 'payroll.manage', 'غير مصرح لك بإنشاء مسير الرواتب.');

        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'payroll_month' => ['required', 'date_format:Y-m'],
            'default_allowance' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ]);

        $branchId = (int) $validated['branch_id'];
        $this->assertBranchAccess($user, $branchId);

        $result = $runner->generate(
            $branchId,
            (string) $validated['payroll_month'],
            (float) ($validated['default_allowance'] ?? 0),
        );

        AuditLogger::logAction($request, 'payroll_generated_from_web', 'payroll_run', (int) $result['id'], [
            'month' => $result['payroll_month'],
            'employees_count' => $result['employees_count'],
            'total_net' => $result['total_net'],
        ], $branchId, $this->hrActor($user));

        return redirect('/admin/hr')->with('status_msg', 'تم إنشاء مسير رواتب ' . $result['payroll_month']
            . ' لعدد ' . $result['employees_count'] . ' موظف، الصافي '
            . number_format((float) $result['total_net'], 2) . ' ' . $result['currency_code'] . '.');
    }

    /** كود موظف غير مستخدم، مش عشوائي ممكن يتكرر. */
    private function nextEmployeeCode(): string
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $code = 'EMP-' . random_int(1000, 9999);
            if (! DB::table('employees')->where('employee_code', $code)->exists()) {
                return $code;
            }
        }

        return 'EMP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }

    /** صلاحيات الدور الشغّال في الجلسة، نفس مرجع بقية شاشات الويب. */
    private function hrPermissions(Request $request, object $user): array
    {
        $activeRole = app(\App\Services\StaffRoles::class)->activeRole($user, $request->session()->get('admin_active_role'));

        return PermissionCatalog::permissionsForRole($activeRole);
    }

    private function requireHrPermission(Request $request, object $user, string $permission, string $message): void
    {
        if (! in_array($permission, $this->hrPermissions($request, $user), true)) {
            abort(403, $message);
        }
    }

    /** @return array{id:int,name:string,role:string,branch_id:int|null} */
    private function hrActor(object $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) ($user->name ?? ''),
            'role' => (string) ($user->role ?? ''),
            'branch_id' => $user->branch_id !== null ? (int) $user->branch_id : null,
        ];
    }
}
