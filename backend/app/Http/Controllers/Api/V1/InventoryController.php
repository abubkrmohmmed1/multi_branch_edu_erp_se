<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    use EnforcesBranchIsolation;
    public function items(Request $request): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $query = DB::table('inventory_items')
            ->join('branches', 'inventory_items.branch_id', '=', 'branches.id')
            ->select('inventory_items.*', 'branches.name as branch_name');

        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            $query->where('inventory_items.branch_id', (int) $erpUser['branch_id']);
        } elseif ($request->filled('branch_id')) {
            $query->where('inventory_items.branch_id', (int) $request->input('branch_id'));
        }

        $items = $query->orderBy('inventory_items.id')->get()->map(function ($item) {
            $item->is_low_stock = (int) $item->quantity_on_hand <= (int) $item->min_threshold;
            return $item;
        });

        return response()->json(['data' => $items]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'in:books,uniform,supplies'],
            'quantity_on_hand' => ['required', 'integer', 'min:0'],
            'min_threshold' => ['required', 'integer', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'currency_code' => ['required', 'string', 'size:3'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $sku = 'MAT-' . random_int(1000, 9999);
        $id = DB::table('inventory_items')->insertGetId([
            ...$validated,
            'sku' => $sku,
            'unit_price' => $validated['unit_price'] ?? 0,
            'currency_code' => strtoupper($validated['currency_code']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'sku' => $sku, ...$validated], 201);
    }

    public function issueItem(Request $request, int $id): JsonResponse
    {
        $item = DB::table('inventory_items')->where('id', $id)->first();
        if (!$item) {
            return response()->json(['message' => 'الصنف غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $item->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $erpUser = $request->attributes->get('erp_user');
        $result = DB::transaction(function () use ($id, $validated, $erpUser) {
            $lockedItem = DB::table('inventory_items')->where('id', $id)->lockForUpdate()->first();
            if (!$lockedItem) {
                return ['error' => 'الصنف غير موجود.', 'code' => 404];
            }

            if ((int) $validated['quantity'] > (int) $lockedItem->quantity_on_hand) {
                return ['error' => 'الكمية المطلوبة غير متوفرة في المستودع.', 'code' => 422];
            }

            $newQty = (int) $lockedItem->quantity_on_hand - (int) $validated['quantity'];
            DB::table('inventory_items')->where('id', $id)->update([
                'quantity_on_hand' => $newQty,
                'updated_at' => now(),
            ]);

            DB::table('audit_logs')->insert([
                'branch_id' => $lockedItem->branch_id,
                'user_id' => $erpUser['id'] ?? null,
                'action' => 'inventory_item_issued',
                'entity_type' => 'inventory_item',
                'entity_id' => $id,
                'payload' => json_encode([
                    'quantity' => (int) $validated['quantity'],
                    'quantity_on_hand' => $newQty,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'id' => $id,
                'quantity_on_hand' => $newQty,
                'is_low_stock' => $newQty <= (int) $lockedItem->min_threshold,
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json($result);
    }

    public function custodies(Request $request): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $query = DB::table('asset_custodies')
            ->join('employees', 'asset_custodies.employee_id', '=', 'employees.id')
            ->join('branches', 'asset_custodies.branch_id', '=', 'branches.id')
            ->select('asset_custodies.*', 'employees.full_name as employee_name', 'branches.name as branch_name');

        if ($erpUser && $erpUser['role'] !== 'super_admin' && $erpUser['branch_id'] !== null) {
            $query->where('asset_custodies.branch_id', (int) $erpUser['branch_id']);
        } elseif ($request->filled('branch_id')) {
            $query->where('asset_custodies.branch_id', (int) $request->input('branch_id'));
        }

        return response()->json(['data' => $query->orderByDesc('asset_custodies.id')->get()]);
    }

    public function assignCustody(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'asset_name' => ['required', 'string', 'max:150'],
            'assigned_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $employee = DB::table('employees')->where('id', $validated['employee_id'])->first();
        if (!$employee || (int) $employee->branch_id !== (int) $validated['branch_id']) {
            return response()->json(['message' => 'الموظف المحدد لا ينتمي إلى هذا الفرع.'], 422);
        }

        $tag = 'AST-' . random_int(1000, 9999);
        $id = DB::table('asset_custodies')->insertGetId([
            ...$validated,
            'asset_tag' => $tag,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'asset_tag' => $tag, 'status' => 'assigned'], 201);
    }

    public function returnCustody(Request $request, int $id): JsonResponse
    {
        $custody = DB::table('asset_custodies')->where('id', $id)->first();
        if (!$custody) {
            return response()->json(['message' => 'العهدة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $custody->branch_id)) {
            return $deny;
        }

        DB::table('asset_custodies')->where('id', $id)->update([
            'status' => 'returned',
            'returned_date' => now()->toDateString(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'status' => 'returned']);
    }
}
