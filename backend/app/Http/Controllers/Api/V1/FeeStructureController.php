<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FinancialSettingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FeeStructureController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('fee_structures');
        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }
        return response()->json(['data' => $query->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'grade_level' => ['required', 'string', 'max:80'],
            'academic_year' => ['nullable', 'string', 'max:16'],
            'tuition_amount' => ['required', 'numeric', 'min:0'],
            'transport_fee' => ['nullable', 'numeric', 'min:0'],
            'sibling_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency_code' => ['nullable', 'string', 'size:3'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $settings = FinancialSettingService::resolveForBranch((int) $validated['branch_id']);

        $id = DB::table('fee_structures')->insertGetId([
            'branch_id' => $validated['branch_id'],
            'grade_level' => $validated['grade_level'],
            'academic_year' => $validated['academic_year'] ?? $settings['active_academic_year'],
            'tuition_amount' => $validated['tuition_amount'],
            'transport_fee' => $validated['transport_fee'] ?? 0,
            'sibling_discount_percent' => $validated['sibling_discount_percent'] ?? $settings['default_sibling_discount_percent'],
            'currency_code' => strtoupper($validated['currency_code'] ?? $settings['default_currency']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id], 201);
    }
}
