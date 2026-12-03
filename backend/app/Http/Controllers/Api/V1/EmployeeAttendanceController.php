<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff Daily & Barcode Attendance Controller (strictly managed by General Director & HR).
 */
class EmployeeAttendanceController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $date = $request->input('date', now()->toDateString());

        $query = DB::table('employee_attendances')
            ->join('employees', 'employee_attendances.employee_id', '=', 'employees.id')
            ->select(
                'employee_attendances.*',
                'employees.full_name as employee_name',
                'employees.email as employee_email',
                'employees.job_title',
                'employees.employee_code'
            )
            ->where('employee_attendances.attendance_date', $date);

        if ($branchId = $this->resolveScopedBranchId($request)) {
            $query->where('employee_attendances.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderBy('employees.full_name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'attendance_date' => ['required', 'date'],
            'status' => ['required', 'in:present,absent,late,excused,on_leave'],
            'check_in_at' => ['nullable', 'string', 'max:10'],
            'check_out_at' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $employee = DB::table('employees')->where('id', $validated['employee_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $employee->branch_id)) {
            return $deny;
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

        return response()->json([
            'employee_id' => $employee->id,
            'attendance_date' => $validated['attendance_date'],
            'status' => $validated['status'],
            'method' => 'manual',
            'check_in_at' => $validated['check_in_at'] ?? null,
            'check_out_at' => $validated['check_out_at'] ?? null,
            'message' => 'تم تسجيل حضور الموظف بنجاح.',
        ], 201);
    }

    public function branchBarcode(Request $request): JsonResponse
    {
        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId === null) {
            $branchId = (int) ($request->input('branch_id') ?: DB::table('branches')->value('id'));
        }
        if (!$branchId) {
            return response()->json(['message' => 'لا توجد أفرع مسجلة بعد.'], 422);
        }
        if ($deny = $this->assertBranchAccess($request, $branchId)) {
            return $deny;
        }

        $branch = DB::table('branches')->where('id', $branchId)->first();
        $date = now()->toDateString();
        $secret = (string) config('app.key', 'madar-erp');
        $sig = strtoupper(substr(hash_hmac('sha256', "{$branchId}|{$date}", $secret), 0, 8));

        $employees = DB::table('employees')
            ->where('branch_id', $branchId)
            ->where('status', 'active')
            ->orderBy('full_name')
            ->get(['id', 'employee_code', 'full_name', 'email', 'job_title']);

        return response()->json([
            'branch_id' => $branchId,
            'branch_name' => $branch?->name ?? '',
            'date' => $date,
            'branch_barcode' => "MADAR-BR-{$branchId}-{$date}-{$sig}",
            'employees' => $employees->map(function ($e) {
                $e->barcode_value = $e->employee_code;
                return $e;
            }),
        ]);
    }

    public function scanBarcode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => ['required', 'string', 'max:120'],
            'attendance_date' => ['nullable', 'date'],
            'cutoff_time' => ['nullable', 'string', 'max:5'],
        ]);

        $raw = strtoupper(trim($validated['barcode']));
        // Supports either bare employee_code (EMP-4821) or prefixed (MADAR-EMP-4821)
        $code = str_starts_with($raw, 'MADAR-') ? substr($raw, 6) : $raw;

        $employee = DB::table('employees')->where('employee_code', $code)->first();
        if (!$employee) {
            return response()->json(['message' => 'الباركود غير مطابق لأي موظف مسجل.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $employee->branch_id)) {
            return $deny;
        }

        $date = $validated['attendance_date'] ?? now()->toDateString();
        $nowTime = now()->format('H:i');
        $cutoff = $validated['cutoff_time'] ?? '08:15';

        $existing = DB::table('employee_attendances')
            ->where('employee_id', $employee->id)
            ->where('attendance_date', $date)
            ->first();

        if (!$existing || empty($existing->check_in_at)) {
            $status = strcmp($nowTime, $cutoff) > 0 ? 'late' : 'present';
            DB::table('employee_attendances')->updateOrInsert(
                ['employee_id' => $employee->id, 'attendance_date' => $date],
                [
                    'branch_id' => $employee->branch_id,
                    'status' => $status,
                    'method' => 'barcode',
                    'check_in_at' => $nowTime,
                    'notes' => 'تسجيل حضور بالباركود',
                    'created_at' => $existing?->created_at ?? now(),
                    'updated_at' => now(),
                ]
            );
            $action = 'check_in';
            $message = "تم تسجيل دخول {$employee->full_name} بالباركود الساعة {$nowTime}" . ($status === 'late' ? ' (متأخر)' : '');
        } elseif (empty($existing->check_out_at)) {
            DB::table('employee_attendances')->where('id', $existing->id)->update([
                'method' => 'barcode',
                'check_out_at' => $nowTime,
                'notes' => trim(($existing->notes ? $existing->notes . ' • ' : '') . "انصراف {$nowTime}"),
                'updated_at' => now(),
            ]);
            $status = $existing->status;
            $action = 'check_out';
            $message = "تم تسجيل انصراف {$employee->full_name} بالباركود الساعة {$nowTime}.";
        } else {
            return response()->json([
                'action' => 'already_completed',
                'employee_id' => $employee->id,
                'employee_name' => $employee->full_name,
                'check_in_at' => $existing->check_in_at,
                'check_out_at' => $existing->check_out_at,
                'message' => "تم تسجيل حضور وانصراف {$employee->full_name} مسبقاً لهذا اليوم.",
            ]);
        }

        DB::table('audit_logs')->insert([
            'branch_id' => $employee->branch_id,
            'action' => "staff_barcode_{$action}",
            'entity_type' => 'employee_attendance',
            'entity_id' => $employee->id,
            'payload' => json_encode(['employee_code' => $code, 'time' => $nowTime, 'date' => $date], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json([
            'action' => $action,
            'status' => $status,
            'method' => 'barcode',
            'employee_id' => $employee->id,
            'employee_name' => $employee->full_name,
            'employee_code' => $employee->employee_code,
            'attendance_date' => $date,
            'time' => $nowTime,
            'message' => $message,
        ], 201);
    }
}
