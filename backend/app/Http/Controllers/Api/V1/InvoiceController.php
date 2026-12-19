<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\StudentCreditService;
use App\Services\FinancialSettingService;
use App\Services\InvoicePrintMetadata;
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
            'data' => InvoicePrintMetadata::attach(collect($paginated->items())),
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

        $issuer = InvoicePrintMetadata::cleanText($request->attributes->get('erp_user')['name'] ?? null);
        $printLines = InvoicePrintMetadata::snapshotLines([
            'tuition' => $tuition,
            'transport' => $transport == 0 ? null : $transport,
            'vat' => $taxAmount == 0 ? null : $taxAmount,
        ]);

        $id = DB::transaction(function () use ($student, $invoiceNumber, $academicYear, $gross, $taxAmount, $discountAmount, $netAmount, $currencyCode, $validated, $dueDays, $ledger, $issuer, $printLines) {
            DB::table('branches')->where('id', $student->branch_id)->lockForUpdate()->first();
            $id = DB::table('invoices')->insertGetId([
                'branch_id' => $student->branch_id,
                'student_id' => $student->id,
                'invoice_number' => $invoiceNumber,
                'issued_by_name' => $issuer,
                'print_lines' => $printLines,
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

            return $id;
        }, 3);

        return response()->json([
            'id' => $id,
            'invoice_number' => $invoiceNumber,
            'gross_amount' => $gross,
            'discount_amount' => $discountAmount,
            'net_amount' => $netAmount,
            'status' => 'unpaid',
        ], 201);
    }

    public function recordPayment(Request $request, int $id, BankPaymentService $payments): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        if (!$invoice) {
            return response()->json(['message' => 'الفاتورة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $validated = $request->validate([
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'payment_channel' => ['required', 'in:cash,bankak,bank_transfer,cheque'],
            'reference_no' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->attributes->get('erp_user');
        $result = $payments->recordDirect((int) $invoice->branch_id, $id, $validated, $user['id'] ?? null);
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json($result, 201);
    }

    public function creditNote(Request $request, int $id, StudentCreditService $credits): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        if (! $invoice) {
            return response()->json(['message' => 'الفاتورة غير موجودة.'], 404);
        }
        $branch = (int) $invoice->branch_id;
        if ($deny = $this->assertBranchAccess($request, $branch)) {
            return $deny;
        }
        $input = $request->validate([
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'request_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $credits->issueNote($branch, $id, $input, (int) $request->attributes->get('erp_user')['id']);

        return response()->json(['data' => $result['data'], 'message' => 'تم إصدار الإشعار الدائن؛ لم تُصرف أموال.'], $result['created'] ? 201 : 200);
    }
}
