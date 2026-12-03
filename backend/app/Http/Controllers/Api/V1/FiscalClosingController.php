<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\JournalPostingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FiscalClosingController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('fiscal_closings')
            ->join('branches', 'fiscal_closings.branch_id', '=', 'branches.id')
            ->select('fiscal_closings.*', 'branches.name as branch_name');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('fiscal_closings.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderByDesc('fiscal_closings.id')->get()]);
    }

    public function closeYear(Request $request, JournalPostingService $ledger): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'closed_year' => ['required', 'string', 'max:16'],
            'next_year' => ['required', 'string', 'max:16'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $alreadyClosed = DB::table('fiscal_closings')
            ->where('branch_id', $validated['branch_id'])
            ->where('closed_year', $validated['closed_year'])
            ->exists();

        if ($alreadyClosed) {
            return response()->json(['message' => 'تم إغلاق هذه السنة المالية مسبقاً لهذا الفرع.'], 422);
        }

        $result = DB::transaction(function () use ($validated, $ledger) {
            $unpaidBalances = DB::table('invoices')
                ->where('branch_id', $validated['branch_id'])
                ->where('academic_year', $validated['closed_year'])
                ->where('status', '!=', 'paid')
                ->selectRaw('student_id, SUM(net_amount - paid_amount) as balance')
                ->groupBy('student_id')
                ->get();

            $totalCarried = 0.0;
            $count = 0;

            foreach ($unpaidBalances as $row) {
                $balance = round((float) $row->balance, 2);
                if ($balance > 0) {
                    DB::table('students')
                        ->where('id', $row->student_id)
                        ->increment('opening_balance', $balance);
                    $totalCarried += $balance;
                    $count++;
                }
            }

            $id = DB::table('fiscal_closings')->insertGetId([
                'branch_id' => $validated['branch_id'],
                'closed_year' => $validated['closed_year'],
                'next_year' => $validated['next_year'],
                'students_carried_count' => $count,
                'total_carried_balance' => round($totalCarried, 2),
                'closed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('account_moves') && $totalCarried > 0) {
                $ledger->postFiscalClosingMove(
                    (int) $validated['branch_id'],
                    round($totalCarried, 2),
                    now()->toDateString(),
                    'SDG',
                    'CLOSE-' . $validated['closed_year']
                );
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'fiscal_year_closed',
                'entity_type' => 'fiscal_closing',
                'entity_id' => $id,
                'payload' => json_encode(['students_carried' => $count, 'total_carried' => $totalCarried], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'id' => $id,
                'students_carried_count' => $count,
                'total_carried_balance' => round($totalCarried, 2),
            ];
        });

        return response()->json([
            ...$result,
            'message' => 'تم إغلاق السنة المالية وترحيل الأرصدة المتبقية بنجاح.',
        ], 201);
    }
}
