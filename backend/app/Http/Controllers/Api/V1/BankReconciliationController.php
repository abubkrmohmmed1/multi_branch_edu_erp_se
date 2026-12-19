<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\PaymentReceiptReviewService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BankReconciliationController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request, BankPaymentService $payments): JsonResponse
    {
        $query = DB::table('bank_statements')
            ->join('branches', 'bank_statements.branch_id', '=', 'branches.id')
            ->whereNull('bank_statements.excluded_at')
            ->select('bank_statements.*', 'branches.name as branch_name');

        $branchId = (int) $request->attributes->get('bank_branch_id');
        if ($branchId !== null) {
            $query->where('bank_statements.branch_id', $branchId);
        }

        $rows = $payments->classify($query->orderByDesc('bank_statements.id')->get());

        $pending = DB::table('pending_bank_payments as pending')
            ->join('invoices', 'invoices.id', '=', 'pending.invoice_id')
            ->whereColumn('invoices.branch_id', 'pending.branch_id')
            ->whereNull('pending.payment_id')
            ->whereNull('pending.cancelled_at')
            ->when($branchId !== null, fn ($q) => $q->where('pending.branch_id', $branchId))
            ->orderByDesc('pending.id')->get([
                'pending.id', 'pending.branch_id', 'pending.reference_no', 'pending.amount',
                'invoices.invoice_number', 'invoices.currency_code',
            ]);

        return response()->json([
            'data' => $rows, 'summary' => BankPaymentService::summarize($rows), 'pending_payments' => $pending,
        ]);
    }

    public function import(Request $request, BankPaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_account_ref' => ['required', 'string', 'max:64'],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'entries' => ['required', 'array', 'min:1', 'max:500'],
            'entries.*.reference_no' => ['required', 'string', 'max:64'],
            'entries.*.amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'entries.*.transaction_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $branch = (int) $validated['branch_id'];
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $user = $request->attributes->get('erp_user');
        $summary = $payments->import($branch, $validated['bank_name'], $validated['bank_account_ref'], $validated['currency_code'], $validated['entries'], $user['id'] ?? null);

        return response()->json([
            'summary' => $summary,
            'message' => $summary['repeated'] > 0
                ? 'البنود المكررة لم تُضف مرة أخرى. راجع الكشف قبل التأكيد.'
                : 'تم استيراد الكشف للمراجعة. لم يُرحّل أي سداد.',
        ], 201);
    }

    public function confirmDirect(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $record = DB::table('pending_bank_payments')->find($id);
        if (!$record) {
            return response()->json(['message' => 'سجل السداد غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $record->branch_id)) {
            return $deny;
        }
        $input = $request->validate([
            'statement_id' => ['required', 'integer', 'min:1'],
            'expected_student_credit' => ['bail', 'nullable', PaymentAmount::positiveRule()],
        ]);
        $user = $request->attributes->get('erp_user');
        $result = $payments->confirmDirect((int) $record->branch_id, $id, (int) $input['statement_id'], $user['id'] ?? null,
            PaymentAmount::cents($input['expected_student_credit'] ?? null) ?? 0,
        );

        return $this->confirmationResponse($result);
    }

    /**
     * List payment notices submitted by Guardians or Staff for the scoped branch.
     */
    public function paymentNotices(Request $request, BankPaymentService $payments): JsonResponse
    {
        $query = DB::table('payment_notices')
            ->join('invoices', 'payment_notices.invoice_id', '=', 'invoices.id')
            ->join('students', 'invoices.student_id', '=', 'students.id')
            ->join('guardians', 'payment_notices.guardian_id', '=', 'guardians.id')
            ->select(
                'payment_notices.*',
                'invoices.invoice_number',
                'invoices.currency_code',
                'invoices.net_amount as invoice_net_amount', 'invoices.paid_amount as invoice_paid_amount',
                'invoices.state as invoice_state', 'invoices.status as invoice_status',
                'students.full_name as student_name',
                'guardians.full_name as guardian_name'
            );

        $branchId = (int) $request->attributes->get('bank_branch_id');
        if ($branchId !== null) {
            $query->where('payment_notices.branch_id', $branchId);
        }

        $rows = $query->orderByDesc('payment_notices.id')->get()->map(function ($row) {
            $hasImg = !empty($row->receipt_image_path);
            $row->has_receipt_image = $hasImg;
            $row->receipt_image_url = $hasImg ? "/api/v1/payment-notices/{$row->id}/receipt" : null;
            return $row;
        });

        return response()->json(['data' => $payments->withNoticeEvidence($rows)]);
    }

    /**
     * Staff (Admissions/Accountant) submits a transfer notice on behalf of a student/parent.
     */
    public function submitByStaff(Request $request, BankPaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'reference_no' => ['required', 'string', 'max:64'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'review_notes' => ['nullable', 'string', 'max:255'],
            'receipt_image_base64' => ['nullable', 'string', 'max:5600000'],
        ]);

        $invoice = DB::table('invoices')->where('id', $validated['invoice_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }

        $guardian = DB::table('students')->where('id', $invoice->student_id)->value('guardian_id');
        if (!$guardian) {
            return response()->json(['message' => 'لا يوجد ولي أمر مرتبط بطالب الفاتورة.'], 422);
        }
        $result = $payments->submitNotice((int) $invoice->branch_id, (int) $invoice->id, $validated, (int) $guardian,
            fn () => empty($validated['receipt_image_base64']) ? [] : self::storeReceiptImageBase64(
                $validated['receipt_image_base64'], (int) $invoice->branch_id,
            ),
        );
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json($result + ['message' => 'تم رفع الإشعار للمطابقة. لم يُرحّل أي سداد.'], 201);
    }

    public function approveNotice(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $notice = DB::table('payment_notices')->find($id);
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }
        $input = $request->validate([
            'statement_id' => ['required', 'integer', 'min:1'],
            'expected_student_credit' => ['bail', 'nullable', PaymentAmount::positiveRule()],
        ]);
        $user = $request->attributes->get('erp_user');
        $result = $payments->confirmNotice((int) $notice->branch_id, $id, (int) $input['statement_id'], $user['id'] ?? null,
            PaymentAmount::cents($input['expected_student_credit'] ?? null) ?? 0,
        );

        return $this->confirmationResponse($result);
    }

    public function confirmNoticeManually(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $notice = DB::table('payment_notices')->find($id);
        if (! $notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }
        $result = $payments->confirmNoticeManually((int) $notice->branch_id, $id, (int) $request->attributes->get('erp_user')['id'],
            $request->validate(BankPaymentService::manualConfirmationRules()));

        return $this->confirmationResponse($result, 'تم تأكيد التحصيل يدوياً وإصدار سند القبض. مطابقة الكشف لم تتم بعد.');
    }

    public function reconcileManualPayment(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $statement = DB::table('bank_statements')->find($id);
        if (! $statement) {
            return response()->json(['message' => 'بند الكشف غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $statement->branch_id)) {
            return $deny;
        }
        $input = $request->validate(['payment_id' => ['required', 'integer', 'min:1']]);
        $result = $payments->reconcileManualPayment((int) $statement->branch_id, $id, (int) $input['payment_id'], (int) $request->attributes->get('erp_user')['id']);

        return $this->confirmationResponse($result, 'تم ربط بند الكشف بسند القبض الحالي دون ترحيل جديد.');
    }

    private function confirmationResponse(array $result, string $message = 'تم تأكيد المطابقة وترحيل السداد وإصدار سند القبض.'): JsonResponse
    {
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error'], 'match_status' => 'review'], $result['code']);
        }

        return response()->json($result + ['message' => $message]);
    }

    public function rejectNotice(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }

        $input = $request->validate(['review_notes' => ['nullable', 'string', 'max:255']]);
        $user = $request->attributes->get('erp_user');
        $result = $payments->rejectNotice((int) $notice->branch_id, $id, $user['id'] ?? null, $input['review_notes'] ?? null);
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json(['message' => 'تم رفض إشعار الدفع.']);
    }

    public function analyzeReceipt(Request $request, int $id, PaymentReceiptReviewService $reader): JsonResponse
    {
        $result = $reader->analyze((int) $request->attributes->get('bank_branch_id'), $id);

        return response()->json(isset($result['error']) ? ['message' => $result['error']] : $result,
            $result['code'] ?? 200, ['Cache-Control' => 'private, no-store']);
    }

    public function receiptImage(Request $request, int $id): JsonResponse|Response
    {
        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }
        if (empty($notice->receipt_image_path) || !Storage::disk('local')->exists($notice->receipt_image_path)) {
            return response()->json(['message' => 'لا توجد صورة إيصال مرفقة لهذا الإشعار.'], 404);
        }

        $bytes = (string) Storage::disk('local')->get($notice->receipt_image_path);
        return response($bytes, 200, [
            'Content-Type' => self::detectImageMime($bytes),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public static function storeReceiptImageBase64(string $base64, int $branchId): array
    {
        $raw = preg_replace('/^data:image\/(png|jpeg|jpg|webp);base64,/i', '', trim($base64)) ?? '';
        $bytes = base64_decode($raw, true);
        if ($bytes === false || strlen($bytes) < 12) {
            return ['error' => 'صورة الإيصال المرفقة غير صالحة.'];
        }
        if (strlen($bytes) > 4 * 1024 * 1024) {
            return ['error' => 'حجم صورة الإيصال يتجاوز الحد الأقصى المسموح (4 ميجابايت).'];
        }

        $ext = null;
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $ext = 'png';
        } elseif (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $ext = 'jpg';
        } elseif (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            $ext = 'webp';
        }

        if ($ext === null) {
            return ['error' => 'صيغة صورة الإيصال يجب أن تكون PNG أو JPEG أو WebP.'];
        }

        $path = "payment_notices/{$branchId}/" . Str::uuid() . ".{$ext}";
        Storage::disk('local')->put($path, $bytes);

        return ['path' => $path];
    }

    public static function detectImageMime(string $bytes): string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        return 'application/octet-stream';
    }
}
