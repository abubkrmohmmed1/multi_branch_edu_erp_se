<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Academics\DailyAttendance;
use App\Services\Academics\Enrollment;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $date = $request->input('date', now()->toDateString());

        $query = DB::table('attendances')
            ->join('students', 'attendances.student_id', '=', 'students.id')
            ->select('attendances.*', 'students.full_name as student_name', 'students.grade_level')
            ->where('attendances.attendance_date', $date)->whereNull('attendances.academic_daily_register_id');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('attendances.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderBy('students.full_name')->get()]);
    }

    public function store(Request $request, Enrollment $enrollment, DailyAttendance $daily): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:present,absent,late,excused'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        return $enrollment->atomic(function () use ($request, $validated, $daily): JsonResponse {
            $student = DB::table('students')->where('id', $validated['student_id'])->first() ?? abort(404);
            if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
                return $deny;
            }
            if ($daily->legacyBlocked((int) $student->id, $validated['attendance_date'])) {
                return response()->json(['message' => 'الطالب مقيد في فصل. استخدم «الجدول والحضور» لتسجيل حضور اليوم.'], 422);
            }
            $isAbsentOrLate = in_array($validated['status'], ['absent', 'late'], true);
            DB::table('attendances')->updateOrInsert(
                ['student_id' => $student->id, 'attendance_date' => $validated['attendance_date']],
                ['branch_id' => $student->branch_id, 'status' => $validated['status'], 'parent_notified' => false,
                    'notes' => $validated['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]
            );

            return response()->json([
                'student_id' => $student->id,
                'attendance_date' => $validated['attendance_date'],
                'status' => $validated['status'],
                'parent_notified' => false,
                'message' => $isAbsentOrLate
                    ? 'تم تسجيل الحالة، ولم يُرسل إشعار لولي الأمر.'
                    : 'تم رصد الحضور بنجاح.',
            ], 201);
        });
    }
}
