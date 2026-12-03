<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BranchController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('branches')->orderBy('id');
        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('id', $branchId);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($quotaError = PermissionCatalog::checkBranchQuotaError()) {
            return response()->json(['message' => $quotaError], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20', 'unique:branches,code'],
            'city' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'currency_code' => ['required', 'string', 'size:3'],
        ]);

        $id = DB::table('branches')->insertGetId([
            ...$validated,
            'currency_code' => strtoupper($validated['currency_code']),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'branch_id' => $id,
            'action' => 'branch_created',
            'entity_type' => 'branch',
            'entity_id' => $id,
            'payload' => json_encode($validated, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json(['id' => $id, ...$validated], 201);
    }
}
