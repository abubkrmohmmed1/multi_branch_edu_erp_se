<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BehaviorController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('behavior_records')
            ->join('students', 'behavior_records.student_id', '=', 'students.id')
            ->leftJoin('guardians', 'students.guardian_id', '=', 'guardians.id')
            ->select(
                'behavior_records.*',
                'students.full_name as student_name',
                'guardians.phone as guardian_phone'
            );

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('behavior_records.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderByDesc('behavior_records.id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'type' => ['required', 'in:positive,warning,violation'],
            'title' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ]);

        $student = DB::table('students')->where('id', $validated['student_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }

        $erpUser = $request->attributes->get('erp_user');
        $id = DB::table('behavior_records')->insertGetId([
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'recorded_by' => $erpUser['id'] ?? null,
            'type' => $validated['type'],
            'title' => $validated['title'],
            'notes' => $validated['notes'] ?? null,
            'parent_notified' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'message' => 'تم تسجيل الملاحظة السلوكية وإشعار ولي الأمر.',
        ], 201);
    }
}
