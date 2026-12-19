<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\StudentCreditService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StudentCreditController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id']]);
        $branch = (int) $input['branch_id'];
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $rows = DB::table('student_credit_entries')->where('branch_id', $branch)->orderByDesc('id')->simplePaginate(50);

        return response()->json($rows);
    }

    public function issueAdditionalFee(Request $request, int $id, StudentCreditService $credits): JsonResponse
    {
        $student = DB::table('students')->find($id);
        if (! $student) {
            return response()->json(['message' => 'الطالب غير موجود.'], 404);
        }
        $branch = (int) $student->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate([
            'academic_year' => ['required', 'string', 'size:9'],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'request_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $credits->issueAdditionalFee($branch, $id, $input, (int) $request->attributes->get('erp_user')['id']);

        return response()->json(['data' => $result['data'], 'message' => 'صدرت فاتورة رسوم إضافية. لم يُخصّص رصيد تلقائياً.'], $result['created'] ? 201 : 200);
    }

    public function allocate(Request $request, int $id, StudentCreditService $credits): JsonResponse
    {
        $credit = DB::table('student_credit_entries')->find($id);
        if (! $credit) {
            return response()->json(['message' => 'الرصيد الدائن غير موجود.'], 404);
        }
        $branch = (int) $credit->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate([
            'invoice_id' => ['required', 'integer', 'min:1'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'request_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $credits->allocate($branch, $id, $input, (int) $request->attributes->get('erp_user')['id']);

        return response()->json(['data' => $result['data'], 'message' => 'تم تخصيص الرصيد إلى الفاتورة. لم تُسجّل حوالة جديدة.'], $result['created'] ? 201 : 200);
    }
}
