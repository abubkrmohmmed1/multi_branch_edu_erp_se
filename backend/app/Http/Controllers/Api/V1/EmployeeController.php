<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class EmployeeController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('employees')
            ->join('branches', 'employees.branch_id', '=', 'branches.id')
            ->leftJoin('erp_roles', 'employees.role_code', '=', 'erp_roles.code')
            ->select(
                'employees.*',
                'branches.name as branch_name',
                'erp_roles.display_name_ar as role_name_ar'
            );

        if ($branchId = $this->resolveScopedBranchId($request)) {
            $query->where('employees.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderByDesc('employees.id')->get()]);
    }

    public function assignableRoles(): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $roles = DB::table('erp_roles')
            ->where('scope', '!=', 'portal')
            ->orderBy('id')
            ->get(['code', 'display_name_ar', 'display_name_en', 'scope']);

        return response()->json(['data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'full_name' => ['required', 'string', 'min:3', 'max:150'],
            'email' => ['nullable', 'email', 'max:150', 'required_if:create_login,true', 'unique:users,email'],
            'job_title' => ['required', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'required_if:create_login,true', 'exists:erp_roles,code'],
            'contract_type' => ['required', 'in:full_time,part_time,contract'],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['required', 'string', 'size:3'],
            'hire_date' => ['required', 'date'],
            'create_login' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:3'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $erpUser = $request->attributes->get('erp_user');
        if (!empty($validated['create_login']) && ($validated['role'] ?? '') === 'super_admin' && ($erpUser['role'] ?? '') !== 'super_admin') {
            return response()->json(['message' => 'غير مصرح لك بإنشاء حساب مدير عام.'], 403);
        }

        $code = 'EMP-' . random_int(1000, 9999);
        $initialPassword = null;

        $id = DB::transaction(function () use ($validated, $code, &$initialPassword) {
            $empId = DB::table('employees')->insertGetId([
                'branch_id' => $validated['branch_id'],
                'employee_code' => $code,
                'full_name' => $validated['full_name'],
                'email' => $validated['email'] ?? null,
                'job_title' => $validated['job_title'],
                'role_code' => $validated['role'] ?? null,
                'contract_type' => $validated['contract_type'],
                'basic_salary' => $validated['basic_salary'],
                'currency_code' => strtoupper($validated['currency_code']),
                'hire_date' => $validated['hire_date'],
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!empty($validated['create_login']) && !empty($validated['email']) && !empty($validated['role'])) {
                $initialPassword = !empty($validated['password']) ? $validated['password'] : '123';
                DB::table('users')->insert([
                    'name' => $validated['full_name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($initialPassword),
                    'must_change_password' => true,
                    'role' => $validated['role'],
                    'branch_id' => $validated['branch_id'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'employee_created',
                'entity_type' => 'employee',
                'entity_id' => $empId,
                'payload' => json_encode([
                    'employee_code' => $code,
                    'full_name' => $validated['full_name'],
                    'email' => $validated['email'] ?? null,
                    'role' => $validated['role'] ?? null,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return $empId;
        });

        unset($validated['password']);
        return response()->json([
            'id' => $id,
            'employee_code' => $code,
            'initial_password' => $initialPassword,
            'must_change_password' => $initialPassword !== null,
            ...$validated,
        ], 201);
    }
}
