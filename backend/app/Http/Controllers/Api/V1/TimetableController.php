<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TimetableController extends Controller
{
    use EnforcesBranchIsolation;
    public function index(Request $request): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $query = DB::table('timetable_slots');

        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            $query->where('branch_id', (int) $erpUser['branch_id']);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }

        if ($request->filled('grade_level')) {
            $query->where('grade_level', $request->input('grade_level'));
        }

        return response()->json([
            'data' => $query->orderBy('day_of_week')->orderBy('period_number')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'grade_level' => ['required', 'string', 'max:80'],
            'day_of_week' => ['required', 'in:sun,mon,tue,wed,thu'],
            'period_number' => ['required', 'integer', 'min:1', 'max:8'],
            'subject_name' => ['required', 'string', 'max:100'],
            'teacher_name' => ['required', 'string', 'max:120'],
            'room_name' => ['required', 'string', 'max:60'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        // Check Teacher Conflict
        $teacherConflict = DB::table('timetable_slots')
            ->where('branch_id', $validated['branch_id'])
            ->where('day_of_week', $validated['day_of_week'])
            ->where('period_number', $validated['period_number'])
            ->where('teacher_name', $validated['teacher_name'])
            ->exists();

        if ($teacherConflict) {
            return response()->json([
                'message' => "تعارض في الجدول: المعلم {$validated['teacher_name']} لديه حصة أخرى في نفس اليوم والحصة.",
            ], 422);
        }

        // Check Room Conflict
        $roomConflict = DB::table('timetable_slots')
            ->where('branch_id', $validated['branch_id'])
            ->where('day_of_week', $validated['day_of_week'])
            ->where('period_number', $validated['period_number'])
            ->where('room_name', $validated['room_name'])
            ->exists();

        if ($roomConflict) {
            return response()->json([
                'message' => "تعارض في الجدول: القاعة {$validated['room_name']} محجوزة لحصة أخرى في نفس التوقيت.",
            ], 422);
        }

        // Check Grade/Class Conflict
        $gradeConflict = DB::table('timetable_slots')
            ->where('branch_id', $validated['branch_id'])
            ->where('grade_level', $validated['grade_level'])
            ->where('day_of_week', $validated['day_of_week'])
            ->where('period_number', $validated['period_number'])
            ->exists();

        if ($gradeConflict) {
            return response()->json([
                'message' => "تعارض في الجدول: الصف {$validated['grade_level']} لديه مادة أخرى مسجلة في نفس الحصة.",
            ], 422);
        }

        $id = DB::table('timetable_slots')->insertGetId([
            ...$validated,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, ...$validated], 201);
    }
}
