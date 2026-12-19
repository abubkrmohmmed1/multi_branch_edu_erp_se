<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\PaymentAmount;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BankReviewController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id']]);
        $branch = (int) $input['branch_id'];
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $statements = DB::table('bank_statements as statements')
            ->leftJoin('payments', function ($join) {
                $join->on('payments.id', '=', 'statements.matched_payment_id')
                    ->on('payments.branch_id', '=', 'statements.branch_id');
            })
            ->where('statements.branch_id', $branch)
            ->whereNull('statements.confirmed_at')
            ->select('statements.*', 'payments.receipt_number as historic_receipt', 'payments.invoice_id as historic_invoice_id')
            ->orderByDesc('statements.id')->simplePaginate(50, pageName: 'statement_page');
        $drafts = DB::table('pending_bank_payments')->where('branch_id', $branch)->whereNull('payment_id')
            ->select('id', 'invoice_id', 'branch_id', 'reference_no', 'amount', 'payment_channel', 'cancelled_at', 'cancellation_reason')
            ->orderByDesc('id')->simplePaginate(50, pageName: 'draft_page');

        return response()->json(['statements' => $statements, 'direct_drafts' => $drafts]);
    }

    public function excludeStatement(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $statement = DB::table('bank_statements')->find($id);
        if (! $statement) {
            return response()->json(['message' => 'بند الكشف غير موجود.'], 404);
        }
        $branch = (int) $statement->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $result = $payments->excludeStatement($branch, $id, (int) $request->attributes->get('erp_user')['id'], $input['reason']);

        return $this->respond($result, 'حُفظ البند للمراجعة واستُبعد من المطابقة. لم يتغير أي مبلغ.');
    }

    public function restoreStatement(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $statement = DB::table('bank_statements')->find($id);
        if (! $statement) {
            return response()->json(['message' => 'بند الكشف غير موجود.'], 404);
        }
        $branch = (int) $statement->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $result = $payments->restoreStatement($branch, $id, (int) $request->attributes->get('erp_user')['id'], $input['reason']);

        return $this->respond($result, 'أعيد البند إلى قائمة المراجعة. لم يتغير أي مبلغ.');
    }

    public function completeEvidence(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $statement = DB::table('bank_statements')->find($id);
        if (! $statement) {
            return response()->json(['message' => 'بند الكشف غير موجود.'], 404);
        }
        $branch = (int) $statement->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate([
            'bank_account_ref' => ['required', 'string', 'max:64'],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $payments->completeLegacyEvidence($branch, $id, (int) $request->attributes->get('erp_user')['id'], $input);

        return $this->respond($result, 'حُفظ رمز الحساب والعملة. ما زالت المطابقة تحتاج إلى تأكيد مستقل.');
    }

    public function reviseDraft(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $draft = DB::table('pending_bank_payments')->find($id);
        if (! $draft) {
            return response()->json(['message' => 'السداد المعلق غير موجود.'], 404);
        }
        $branch = (int) $draft->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate([
            'invoice_id' => ['required', 'integer', 'min:1'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'reference_no' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $payments->reviseDirectDraft($branch, $id, (int) $request->attributes->get('erp_user')['id'], $input);

        return $this->respond($result, 'صُحح السجل المعلق نفسه. لم يسجل أي تحصيل؛ أكد المطابقة بشكل مستقل.');
    }

    public function cancelDraft(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $draft = DB::table('pending_bank_payments')->find($id);
        if (! $draft) {
            return response()->json(['message' => 'السداد المعلق غير موجود.'], 404);
        }
        $branch = (int) $draft->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $result = $payments->cancelDirectDraft($branch, $id, (int) $request->attributes->get('erp_user')['id'], $input['reason']);

        return $this->respond($result, 'أُلغي سجل السداد المعلق فقط. لم يتغير أي مبلغ.');
    }

    private function respond(array $result, string $message): JsonResponse
    {
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json(['message' => $message]);
    }
}
