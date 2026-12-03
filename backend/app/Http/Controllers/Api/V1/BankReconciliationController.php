<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\JournalPostingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BankReconciliationController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('bank_statements')
            ->join('branches', 'bank_statements.branch_id', '=', 'branches.id')
            ->select('bank_statements.*', 'branches.name as branch_name');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('bank_statements.branch_id', $branchId);
        }

        $rows = $query->orderByDesc('bank_statements.id')->get();

        return response()->json([
            'data' => $rows,
            'summary' => [
                'matched' => $rows->where('match_status', 'matched')->count(),
                'unmatched' => $rows->where('match_status', 'unmatched')->count(),
                'amount_mismatch' => $rows->where('match_status', 'amount_mismatch')->count(),
            ],
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'bank_name' => ['required', 'string', 'max:100'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.reference_no' => ['required', 'string', 'max:64'],
            'entries.*.amount' => ['required', 'numeric', 'min:0.01'],
            'entries.*.transaction_date' => ['required', 'date'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $results = DB::transaction(function () use ($validated) {
            $summary = ['matched' => 0, 'unmatched' => 0, 'amount_mismatch' => 0];

            foreach ($validated['entries'] as $entry) {
                $ref = trim($entry['reference_no']);
                $payment = DB::table('payments')
                    ->where('branch_id', $validated['branch_id'])
                    ->where('reference_no', $ref)
                    ->first();

                $status = 'unmatched';
                $matchedPaymentId = null;

                if ($payment) {
                    $matchedPaymentId = $payment->id;
                    $status = abs((float) $payment->amount - (float) $entry['amount']) < 0.01
                        ? 'matched'
                        : 'amount_mismatch';
                }

                $summary[$status]++;

                DB::table('bank_statements')->insert([
                    'branch_id' => $validated['branch_id'],
                    'bank_name' => $validated['bank_name'],
                    'reference_no' => $ref,
                    'amount' => $entry['amount'],
                    'transaction_date' => $entry['transaction_date'],
                    'matched_payment_id' => $matchedPaymentId,
                    'match_status' => $status,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $validated['branch_id'],
                'action' => 'bank_statement_reconciled',
                'entity_type' => 'bank_statement',
                'entity_id' => 0,
                'payload' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return $summary;
        });

        return response()->json([
            'summary' => $results,
            'message' => 'تم استيراد كشف البنك وإجراء المطابقة التلقائية.',
        ], 201);
    }

    /**
     * List payment notices submitted by Guardians or Staff for the scoped branch.
     */
    public function paymentNotices(Request $request): JsonResponse
    {
        $query = DB::table('payment_notices')
            ->join('invoices', 'payment_notices.invoice_id', '=', 'invoices.id')
            ->join('students', 'invoices.student_id', '=', 'students.id')
            ->join('guardians', 'payment_notices.guardian_id', '=', 'guardians.id')
            ->select(
                'payment_notices.*',
                'invoices.invoice_number',
                'invoices.currency_code',
                'students.full_name as student_name',
                'guardians.full_name as guardian_name'
            );

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('payment_notices.branch_id', $branchId);
        }

        $rows = $query->orderByDesc('payment_notices.id')->get()->map(function ($row) {
            $hasImg = !empty($row->receipt_image_path);
            $row->has_receipt_image = $hasImg;
            $row->receipt_image_url = $hasImg ? "/api/v1/payment-notices/{$row->id}/receipt" : null;
            return $row;
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * Staff (Admissions/Accountant) submits a transfer notice on behalf of a student/parent.
     */
    public function submitByStaff(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'reference_no' => ['required', 'string', 'max:64'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'review_notes' => ['nullable', 'string', 'max:255'],
            'receipt_image_base64' => ['nullable', 'string', 'max:5600000'],
        ]);

        $invoice = DB::table('invoices')->where('id', $validated['invoice_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }

        $ref = trim($validated['reference_no']);
        $dupPayment = DB::table('payments')
            ->where('branch_id', $invoice->branch_id)
            ->where('reference_no', $ref)
            ->exists();
        $dupNotice = DB::table('payment_notices')
            ->where('branch_id', $invoice->branch_id)
            ->where('reference_no', $ref)
            ->whereIn('status', ['pending', 'approved'])
            ->exists();

        if ($dupPayment || $dupNotice) {
            return response()->json(['message' => 'رقم المرجع البنكي مستخدم مسبقاً في عملية أخرى.'], 422);
        }

        $receiptPath = null;
        if (!empty($validated['receipt_image_base64'])) {
            $stored = self::storeReceiptImageBase64(
                (string) $validated['receipt_image_base64'],
                (int) $invoice->branch_id
            );
            if (isset($stored['error'])) {
                return response()->json(['message' => $stored['error']], 422);
            }
            $receiptPath = $stored['path'];
        }

        $student = DB::table('students')->where('id', $invoice->student_id)->first();
        $noticeId = DB::table('payment_notices')->insertGetId([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'guardian_id' => $student->guardian_id,
            'amount' => $validated['amount'],
            'bank_name' => $validated['bank_name'] ?? 'بنك الخرطوم - بنكك',
            'reference_no' => $ref,
            'receipt_image_path' => $receiptPath,
            'status' => 'pending',
            'review_notes' => $validated['review_notes'] ?? 'مرفوع بواسطة موظف الفرع',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $noticeId,
            'status' => 'pending',
            'has_receipt_image' => $receiptPath !== null,
            'message' => 'تم رفع إشعار التحويل البنكي بنجاح وإرساله للمحاسب للمطابقة.',
        ], 201);
    }

    /**
     * Accountant approves a transfer notice atomically inside a DB transaction.
     */
    public function approveNotice(Request $request, int $id, JournalPostingService $ledger): JsonResponse
    {
        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }
        $erpUser = $request->attributes->get('erp_user');

        $result = DB::transaction(function () use ($notice, $erpUser, $ledger) {
            $lockedNotice = DB::table('payment_notices')->where('id', $notice->id)->lockForUpdate()->first();
            if (!$lockedNotice || $lockedNotice->status !== 'pending') {
                return ['error' => 'تمت مراجعة هذا الإشعار مسبقاً.', 'code' => 422];
            }

            $dupPayment = DB::table('payments')
                ->where('branch_id', $lockedNotice->branch_id)
                ->where('reference_no', $lockedNotice->reference_no)
                ->exists();
            if ($dupPayment) {
                return ['error' => 'تم استخدام رقم المرجع هذا في دفعة معتمدة مسبقاً.', 'code' => 422];
            }

            $invoice = DB::table('invoices')->where('id', $lockedNotice->invoice_id)->lockForUpdate()->first();
            if (!$invoice) {
                return ['error' => 'الفاتورة المرتبطة غير موجودة.', 'code' => 404];
            }
            $remaining = round((float) $invoice->net_amount - (float) $invoice->paid_amount, 2);
            if ((float) $lockedNotice->amount > $remaining) {
                return ['error' => "مبلغ الإشعار يتجاوز المتبقي على الفاتورة ({$remaining}).", 'code' => 422];
            }

            $receiptNumber = 'RCP-' . now()->format('ym') . '-' . random_int(1000, 9999);
            $newPaid = round((float) $invoice->paid_amount + (float) $lockedNotice->amount, 2);
            $newStatus = $newPaid >= (float) $invoice->net_amount ? 'paid' : 'partial';

            $paymentId = DB::table('payments')->insertGetId([
                'branch_id' => $invoice->branch_id,
                'invoice_id' => $invoice->id,
                'receipt_number' => $receiptNumber,
                'amount' => $lockedNotice->amount,
                'payment_channel' => 'bankak',
                'reference_no' => $lockedNotice->reference_no,
                'paid_at' => now(),
                'notes' => "اعتماد إشعار التحويل ({$lockedNotice->bank_name})",
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('invoices')->where('id', $invoice->id)->update([
                'paid_amount' => $newPaid,
                'status' => $newStatus,
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('account_moves')) {
                $ledger->postPaymentMove(
                    (int) $invoice->branch_id,
                    (float) $lockedNotice->amount,
                    now()->toDateString(),
                    $invoice->currency_code ?? 'SDG',
                    'BNK',
                    $receiptNumber,
                    (int) $invoice->student_id
                );
            }

            $matchedStatement = DB::table('bank_statements')
                ->where('branch_id', $invoice->branch_id)
                ->where('reference_no', $lockedNotice->reference_no)
                ->where('match_status', 'unmatched')
                ->first();

            if ($matchedStatement) {
                $stmtUpdate = [
                    'matched_payment_id' => $paymentId,
                    'match_status' => 'matched',
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('bank_statements', 'reconciled')) {
                    $stmtUpdate['reconciled'] = true;
                }
                DB::table('bank_statements')->where('id', $matchedStatement->id)->update($stmtUpdate);

                if (Schema::hasTable('bank_reconciliation_matches')) {
                    DB::table('bank_reconciliation_matches')->insert([
                        'branch_id' => $invoice->branch_id,
                        'bank_statement_id' => $matchedStatement->id,
                        'payment_id' => $paymentId,
                        'payment_notice_id' => $lockedNotice->id,
                        'matched_amount' => $lockedNotice->amount,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::table('payment_notices')->where('id', $lockedNotice->id)->update([
                'status' => 'approved',
                'reviewed_by' => $erpUser['id'] ?? null,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('audit_logs')->insert([
                'branch_id' => $invoice->branch_id,
                'user_id' => $erpUser['id'] ?? null,
                'action' => 'payment_notice_approved',
                'entity_type' => 'payment_notice',
                'entity_id' => $lockedNotice->id,
                'payload' => json_encode(['receipt_number' => $receiptNumber, 'reference_no' => $lockedNotice->reference_no], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return ['receipt_number' => $receiptNumber, 'invoice_status' => $newStatus];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json([
            ...$result,
            'message' => 'تم اعتماد الإشعار وإصدار سند القبض وتحديث الفاتورة بنجاح.',
        ]);
    }

    public function rejectNotice(Request $request, int $id): JsonResponse
    {
        $notice = DB::table('payment_notices')->where('id', $id)->first();
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $notice->branch_id)) {
            return $deny;
        }

        $erpUser = $request->attributes->get('erp_user');
        DB::table('payment_notices')->where('id', $notice->id)->update([
            'status' => 'rejected',
            'reviewed_by' => $erpUser['id'] ?? null,
            'reviewed_at' => now(),
            'review_notes' => $request->input('review_notes', 'تعذر التحقق من رقم المرجع'),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'تم رفض إشعار الدفع وإخطار ولي الأمر.']);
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
