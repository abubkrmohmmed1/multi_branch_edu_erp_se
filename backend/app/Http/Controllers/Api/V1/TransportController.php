<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransportController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('transport_routes')
            ->join('branches', 'transport_routes.branch_id', '=', 'branches.id')
            ->select('transport_routes.*', 'branches.name as branch_name');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('transport_routes.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderBy('transport_routes.id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'route_name' => ['required', 'string', 'max:120'],
            'driver_name' => ['required', 'string', 'max:120'],
            'driver_phone' => ['required', 'string', 'max:30'],
            'vehicle_plate' => ['required', 'string', 'max:40'],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['required', 'string', 'size:3'],
            'capacity' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $id = DB::table('transport_routes')->insertGetId([
            ...$validated,
            'currency_code' => strtoupper($validated['currency_code']),
            'capacity' => $validated['capacity'] ?? 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, ...$validated], 201);
    }

    public function assignStudent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'transport_route_id' => ['required', 'integer', 'exists:transport_routes,id'],
        ]);

        $student = DB::table('students')->where('id', $validated['student_id'])->first();
        $route = DB::table('transport_routes')->where('id', $validated['transport_route_id'])->first();

        if ((int) $student->branch_id !== (int) $route->branch_id) {
            return response()->json(['message' => 'خط الترحيل يجب أن يتبع لنفس فرع الطالب.'], 422);
        }

        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }

        DB::table('students')->where('id', $student->id)->update([
            'transport_route_id' => $route->id,
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'تم ربط الطالب بخط الترحيل بنجاح.']);
    }
}
