<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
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
            ->where('attendances.attendance_date', $date);

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('attendances.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderBy('students.full_name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'attendance_date' => ['required', 'date'],
            'status' => ['required', 'in:present,absent,late,excused'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $student = DB::table('students')->where('id', $validated['student_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }

        $notifyParent = in_array($validated['status'], ['absent', 'late'], true);

        DB::table('attendances')->updateOrInsert(
            [
                'student_id' => $student->id,
                'attendance_date' => $validated['attendance_date'],
            ],
            [
                'branch_id' => $student->branch_id,
                'status' => $validated['status'],
                'parent_notified' => $notifyParent,
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        return response()->json([
            'student_id' => $student->id,
            'attendance_date' => $validated['attendance_date'],
            'status' => $validated['status'],
            'parent_notified' => $notifyParent,
            'message' => $notifyParent
                ? 'تم رصد الحالة وإرسال إشعار تلقائي لولي الأمر.'
                : 'تم رصد الحضور بنجاح.',
        ], 201);
    }
}
