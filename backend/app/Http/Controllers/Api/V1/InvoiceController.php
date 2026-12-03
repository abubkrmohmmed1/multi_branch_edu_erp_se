<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\JournalPostingService;
use App\Services\FinancialSettingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InvoiceController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('invoices')
            ->join('students', 'invoices.student_id', '=', 'students.id')
            ->join('branches', 'invoices.branch_id', '=', 'branches.id')
            ->select(
                'invoices.*',
                'students.full_name as student_name',
                'students.academic_code',
                'branches.name as branch_name'
            );

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('invoices.branch_id', $branchId);
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 100);
        $paginated = $query->orderByDesc('invoices.id')->paginate($perPage);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    public function store(Request $request, JournalPostingService $ledger): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'fee_structure_id' => ['nullable', 'integer', 'exists:fee_structures,id'],
            'academic_year' => ['nullable', 'string', 'max:16'],
            'include_transport' => ['nullable', 'boolean'],
            'due_date' => ['nullable', 'date'],
        ]);

        $student = DB::table('students')->where('id', $validated['student_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }
        $branch = DB::table('branches')->where('id', $student->branch_id)->first();
        $settings = FinancialSettingService::resolveForBranch((int) $student->branch_id);
        $academicYear = $validated['academic_year'] ?? $settings['active_academic_year'] ?? '2026-2027';

        if (!empty($validated['fee_structure_id'])) {
            $fee = DB::table('fee_structures')
                ->where('id', $validated['fee_structure_id'])
                ->where('branch_id', $student->branch_id)
                ->first();
        } else {
            $fee = DB::table('fee_structures')
                ->where('branch_id', $student->branch_id)
                ->where('grade_level', $student->grade_level)
                ->where('academic_year', $academicYear)
                ->first();
        }

        if (!$fee) {
            return response()->json([
                'message' => "لم يُحدَّد هيكل رسوم للصف ({$student->grade_level}) في العام ({$academicYear}). يرجى إضافته من هياكل الرسوم أولاً.",
            ], 422);
        }

        $tuition = (float) $fee->tuition_amount;
        $transport = ($validated['include_transport'] ?? false) ? (float) $fee->transport_fee : 0.0;
        $gross = $tuition + $transport;
        $discountPercent = (float) ($student->sibling_discount_percent ?? 0);
        $discountAmount = round($tuition * ($discountPercent / 100), 2);
        $taxPercent = (float) ($settings['tax_vat_percent'] ?? 0);
        $taxAmount = round(($gross - $discountAmount) * ($taxPercent / 100), 2);
        $netAmount = round($gross - $discountAmount + $taxAmount, 2);

        $invoiceNumber = 'INV-' . now()->format('ym') . '-' . random_int(1000, 9999);
        $dueDays = max(1, (int) ($settings['default_invoice_due_days'] ?? 30));

        $currencyCode = $fee->currency_code ?? $settings['default_currency'] ?? $branch->currency_code ?? 'SDG';

        $id = DB::table('invoices')->insertGetId([
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'invoice_number' => $invoiceNumber,
            'academic_year' => $academicYear,
            'gross_amount' => $gross + $taxAmount,
            'discount_amount' => $discountAmount,
            'net_amount' => $netAmount,
            'paid_amount' => 0,
            'currency_code' => $currencyCode,
            'status' => 'unpaid',
            'due_date' => $validated['due_date'] ?? now()->addDays($dueDays)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (Schema::hasTable('account_moves')) {
            $moveId = $ledger->postInvoiceMove(
                (int) $student->branch_id,
                (float) $netAmount,
                now()->toDateString(),
                $currencyCode,
                $invoiceNumber,
                (int) $student->id
            );

            if (Schema::hasColumn('invoices', 'move_id')) {
                DB::table('invoices')->where('id', $id)->update([
                    'move_id' => $moveId,
                    'state' => 'posted',
                    'updated_at' => now(),
                ]);
            }
        }

        DB::table('audit_logs')->insert([
            'branch_id' => $student->branch_id,
            'action' => 'invoice_created',
            'entity_type' => 'invoice',
            'entity_id' => $id,
            'payload' => json_encode(['invoice_number' => $invoiceNumber, 'net_amount' => $netAmount], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'invoice_number' => $invoiceNumber,
            'gross_amount' => $gross,
            'discount_amount' => $discountAmount,
            'net_amount' => $netAmount,
            'status' => 'unpaid',
        ], 201);
    }

    public function recordPayment(Request $request, int $id, JournalPostingService $ledger): JsonResponse
    {
        $invoice = DB::table('invoices')->where('id', $id)->first();
        if (!$invoice) {
            return response()->json(['message' => 'الفاتورة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_channel' => ['required', 'in:cash,bankak,bank_transfer,cheque'],
            'reference_no' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $ref = isset($validated['reference_no']) ? trim($validated['reference_no']) : null;
        $erpUser = $request->attributes->get('erp_user');

        $result = DB::transaction(function () use ($invoice, $validated, $ref, $erpUser, $ledger) {
            $lockedInvoice = DB::table('invoices')->where('id', $invoice->id)->lockForUpdate()->first();
            if (!$lockedInvoice) {
                return ['error' => 'الفاتورة غير موجودة.', 'code' => 404];
            }

            if ($ref) {
                $dup = DB::table('payments')
                    ->where('branch_id', $lockedInvoice->branch_id)
                    ->where('reference_no', $ref)
                    ->exists();
                if ($dup) {
                    return ['error' => 'رقم المرجع البنكي مستخدم مسبقاً في عملية سداد أخرى.', 'code' => 422];
                }
            }

            $remaining = round((float) $lockedInvoice->net_amount - (float) $lockedInvoice->paid_amount, 2);
            if ((float) $validated['amount'] > $remaining) {
                return ['error' => "المبلغ المدفوع يتجاوز المتبقي على الفاتورة ({$remaining}).", 'code' => 422];
            }

            $receiptNumber = 'RCP-' . now()->format('ym') . '-' . random_int(1000, 9999);
            $newPaid = round((float) $lockedInvoice->paid_amount + (float) $validated['amount'], 2);
            $newStatus = $newPaid >= (float) $lockedInvoice->net_amount ? 'paid' : 'partial';

            DB::table('payments')->insert([
                'branch_id' => $lockedInvoice->branch_id,
                'invoice_id' => $lockedInvoice->id,
                'receipt_number' => $receiptNumber,
                'amount' => $validated['amount'],
                'payment_channel' => $validated['payment_channel'],
                'reference_no' => $ref,
                'paid_at' => now(),
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('invoices')->where('id', $lockedInvoice->id)->update([
                'paid_amount' => $newPaid,
                'status' => $newStatus,
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('account_moves')) {
                $journalCode = $validated['payment_channel'] === 'cash' ? 'CSH' : 'BNK';
                $ledger->postPaymentMove(
                    (int) $lockedInvoice->branch_id,
                    (float) $validated['amount'],
                    now()->toDateString(),
                    $lockedInvoice->currency_code ?? 'SDG',
                    $journalCode,
                    $receiptNumber,
                    (int) $lockedInvoice->student_id
                );
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $lockedInvoice->branch_id,
                'user_id' => $erpUser['id'] ?? null,
                'action' => 'payment_recorded',
                'entity_type' => 'invoice',
                'entity_id' => $lockedInvoice->id,
                'payload' => json_encode([
                    'receipt_number' => $receiptNumber,
                    'amount' => $validated['amount'],
                    'channel' => $validated['payment_channel'],
                    'reference_no' => $ref,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'receipt_number' => $receiptNumber,
                'paid_amount' => $newPaid,
                'remaining_amount' => round((float) $lockedInvoice->net_amount - $newPaid, 2),
                'status' => $newStatus,
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json($result, 201);
    }

    public function creditNote(Request $request, int $id, JournalPostingService $ledger): JsonResponse
    {
        $invoice = DB::table('invoices')->where('id', $id)->first();
        if (!$invoice) {
            return response()->json(['message' => 'الفاتورة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $erpUser = $request->attributes->get('erp_user');

        $result = DB::transaction(function () use ($invoice, $validated, $erpUser, $ledger) {
            $locked = DB::table('invoices')->where('id', $invoice->id)->lockForUpdate()->first();
            $remaining = round((float) $locked->net_amount - (float) $locked->paid_amount, 2);
            $creditAmount = isset($validated['amount'])
                ? min((float) $validated['amount'], (float) $locked->net_amount)
                : ($remaining > 0 ? $remaining : (float) $locked->net_amount);

            $moveId = $ledger->postCreditNoteMove(
                (int) $locked->branch_id,
                $creditAmount,
                now()->toDateString(),
                $locked->currency_code ?? 'SDG',
                'CN-' . $locked->invoice_number,
                (int) $locked->student_id,
                isset($locked->move_id) ? (int) $locked->move_id : null
            );

            $update = ['updated_at' => now()];
            if ((float) $locked->paid_amount <= 0) {
                $newStatus = 'paid';
                $update['net_amount'] = 0;
                $update['status'] = $newStatus;
                if (Schema::hasColumn('invoices', 'state')) {
                    $update['state'] = 'cancel';
                }
            } else {
                $newNet = max(0, round((float) $locked->net_amount - $creditAmount, 2));
                $newStatus = $newNet <= (float) $locked->paid_amount ? 'paid' : 'partial';
                $update['net_amount'] = $newNet;
                $update['status'] = $newStatus;
            }

            DB::table('invoices')->where('id', $locked->id)->update($update);

            DB::table('audit_logs')->insert([
                'branch_id' => $locked->branch_id,
                'user_id' => $erpUser['id'] ?? null,
                'action' => 'invoice_credit_note',
                'entity_type' => 'invoice',
                'entity_id' => $locked->id,
                'payload' => json_encode([
                    'move_id' => $moveId,
                    'credit_amount' => $creditAmount,
                    'reason' => $validated['reason'] ?? null,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return [
                'invoice_id' => $locked->id,
                'move_id' => $moveId,
                'credit_amount' => $creditAmount,
                'status' => $newStatus,
            ];
        });

        return response()->json($result, 201);
    }
}
