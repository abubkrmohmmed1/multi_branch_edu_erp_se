<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QuestionBankController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('question_bank');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }
        if ($request->filled('subject_name')) {
            $query->where('subject_name', $request->input('subject_name'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'grade_level' => ['required', 'string', 'max:80'],
            'subject_name' => ['required', 'string', 'max:100'],
            'question_text' => ['required', 'string', 'min:4'],
            'question_type' => ['required', 'in:mcq,essay,true_false'],
            'difficulty' => ['required', 'in:easy,medium,hard'],
            'answer_key' => ['nullable', 'string', 'max:255'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $id = DB::table('question_bank')->insertGetId([
            ...$validated,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, ...$validated], 201);
    }
}
