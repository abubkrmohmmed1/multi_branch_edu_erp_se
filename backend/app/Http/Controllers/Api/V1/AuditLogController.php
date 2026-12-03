<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditLogController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveScopedBranchId($request);
        if ($scopedBranchId === null && $request->filled('branch_id')) {
            $scopedBranchId = (int) $request->input('branch_id');
        }

        $query = DB::table('audit_logs')
            ->leftJoin('branches', 'audit_logs.branch_id', '=', 'branches.id')
            ->leftJoin('users', 'audit_logs.user_id', '=', 'users.id');

        $hasActorName = Schema::hasColumn('audit_logs', 'actor_name');
        $hasActorRole = Schema::hasColumn('audit_logs', 'actor_role');
        $hasIp = Schema::hasColumn('audit_logs', 'ip_address');

        $select = [
            'audit_logs.id',
            'audit_logs.branch_id',
            'branches.name as branch_name',
            'audit_logs.user_id',
            'users.name as user_name',
            'users.email as user_email',
            'users.role as user_role',
            'audit_logs.action',
            'audit_logs.entity_type',
            'audit_logs.entity_id',
            'audit_logs.payload',
            'audit_logs.created_at',
        ];
        if ($hasActorName) {
            $select[] = 'audit_logs.actor_name';
        }
        if ($hasActorRole) {
            $select[] = 'audit_logs.actor_role';
        }
        if ($hasIp) {
            $select[] = 'audit_logs.ip_address';
        }

        $query->select($select);

        if ($scopedBranchId !== null) {
            $query->where('audit_logs.branch_id', $scopedBranchId);
        }
        if ($request->filled('user_id')) {
            $query->where('audit_logs.user_id', (int) $request->input('user_id'));
        }
        if ($request->filled('action')) {
            $query->where('audit_logs.action', 'like', '%' . trim((string) $request->input('action')) . '%');
        }
        if ($request->filled('entity_type')) {
            $query->where('audit_logs.entity_type', trim((string) $request->input('entity_type')));
        }
        if ($request->filled('from_date')) {
            $query->whereDate('audit_logs.created_at', '>=', (string) $request->input('from_date'));
        }
        if ($request->filled('to_date')) {
            $query->whereDate('audit_logs.created_at', '<=', (string) $request->input('to_date'));
        }
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term, $hasActorName) {
                $q->where('audit_logs.action', 'like', $term)
                    ->orWhere('audit_logs.entity_type', 'like', $term)
                    ->orWhere('users.name', 'like', $term)
                    ->orWhere('users.email', 'like', $term);
                if ($hasActorName) {
                    $q->orWhere('audit_logs.actor_name', 'like', $term);
                }
            });
        }

        $perPage = min(100, max(10, (int) $request->input('per_page', 50)));
        $paginator = $query->orderByDesc('audit_logs.id')->paginate($perPage);

        $rows = collect($paginator->items())->map(function ($row) {
            $decodedPayload = null;
            if (!empty($row->payload)) {
                $decodedPayload = json_decode((string) $row->payload, true);
            }
            return [
                'id' => $row->id,
                'branch_id' => $row->branch_id,
                'branch_name' => $row->branch_name ?? 'الإدارة العامة',
                'user_id' => $row->user_id,
                'actor_name' => $row->actor_name ?? $row->user_name ?? 'النظام',
                'actor_role' => $row->actor_role ?? $row->user_role ?? 'system',
                'user_email' => $row->user_email,
                'ip_address' => $row->ip_address ?? null,
                'action' => $row->action,
                'entity_type' => $row->entity_type,
                'entity_id' => $row->entity_id,
                'payload' => $decodedPayload,
                'created_at' => $row->created_at,
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
