<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\InvoiceRegister;
use App\Services\Accounting\AnnualInvoiceService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Accounting\StudentCreditService;
use App\Services\FinancialSettingService;
use App\Services\InvoicePrintMetadata;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'min:2', 'max:100'], 'status' => ['nullable', 'in:'.implode(',', InvoiceRegister::STATES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:200'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'pagination' => ['nullable', 'in:cursor'], 'cursor' => ['nullable', 'string', 'max:180'],
        ]);
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor['branch_id'] !== null || in_array($actor['role'], ['finance_manager', 'super_admin'], true), 403);
        $scope = $actor['branch_id'] ?? $this->resolveScopedBranchId($request);
        $query = InvoiceRegister::filter(InvoiceRegister::query($scope), $scope, trim($filters['q'] ?? ''), $filters['status'] ?? '');
        if (($filters['pagination'] ?? null) === 'cursor') {
            $query->select('invoices.id', 'invoices.invoice_number', 'invoices.branch_id', 'invoices.state', 'invoices.status',
                'invoices.net_amount', 'invoices.paid_amount', 'invoices.currency_code', 'students.full_name as student_name', 'branches.name as branch_name');
            $page = InvoiceRegister::cursorPage($query, min($filters['per_page'] ?? 25, 50), 'cursor', $filters['cursor'] ?? null);
            $data = collect($page->items());
            $meta = ['next_cursor' => $page->nextCursor()?->encode(), 'previous_cursor' => $page->previousCursor()?->encode()];
        } else {
            // Preserve the response contract for existing installed clients using numbered pages.
            $page = $query->orderByDesc('invoices.id')->paginate($filters['per_page'] ?? 50);
            $data = InvoicePrintMetadata::attach(collect($page->items()));
            $meta = ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
        }

        return response()->json([
            'data' => $data->each(function ($inv) {
                $inv->display_state = InvoiceRegister::state($inv);
                unset($inv->register_id);
            }),
            'meta' => $meta,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'integer', 'min:1']]);
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor['branch_id'] !== null || in_array($actor['role'], ['finance_manager', 'super_admin'], true), 403);
        $scope = $actor['branch_id'] ?? $this->resolveScopedBranchId($request);
        $invoice = InvoiceRegister::query($scope)->where('invoices.id', $id)->firstOrFail();

        return response()->json((array) InvoiceRegister::detail($invoice, $actor['role'], $actor['permissions'], $scope !== null));
    }

    public function store(Request $request, AnnualInvoiceService $annual): JsonResponse
    {
        $input = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'fee_structure_id' => ['nullable', 'integer', 'exists:fee_structures,id'],
            'academic_year' => ['nullable', 'string', 'max:16'],
            'include_transport' => ['nullable', 'boolean'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'request_key' => ['nullable', 'uuid'],
            'draft' => ['nullable', 'boolean'],
        ] + AnnualInvoiceService::itemRules());
        $student = DB::table('students')->find($input['student_id']);
        if ($deny = $this->annualAccess($request, (int) $student->branch_id)) {
            return $deny;
        }
        $settings = FinancialSettingService::resolveForBranch((int) $student->branch_id);
        $year = trim($input['academic_year'] ?? $settings['active_academic_year'] ?? '2026-2027');
        if (! preg_match('/\A([0-9]{4})-([0-9]{4})\z/', $year, $parts) || (int) $parts[2] !== (int) $parts[1] + 1) {
            throw ValidationException::withMessages(['academic_year' => 'أدخل سنة دراسية بصيغة سنة البداية-سنة النهاية.']);
        }
        $actor = $request->attributes->get('erp_user');
        $result = $annual->issue($student, $year, $input, (int) $actor['id'], $actor['name'] ?? null,
            fn ($lockedStudent) => $this->quoteAnnual($lockedStudent, $year, $settings, $input));

        return $this->annualResponse($result['invoice'], $result['created'] ? 201 : 200, ['created' => $result['created']]);
    }

    private function quoteAnnual(object $student, string $year, array $settings, array $input): array
    {
        $fee = DB::table('fee_structures')->where('branch_id', $student->branch_id)->where('academic_year', $year)
            ->where('grade_level', $student->grade_level)
            ->when(! empty($input['fee_structure_id']), fn ($q) => $q->where('id', $input['fee_structure_id']))
            ->orderBy('id')->limit(2)->get();
        if ($fee->count() > 1) {
            throw ValidationException::withMessages(['fee_structure_id' => 'يوجد أكثر من هيكل رسوم للصف والسنة، اختر الهيكل المقصود.']);
        }
        $fee = $fee->first();
        if (! $fee) {
            throw ValidationException::withMessages(['fee_structure_id' => 'لم يُحدد هيكل رسوم للصف والسنة داخل الفرع.']);
        }
        $tuition = PaymentAmount::cents($fee->tuition_amount);
        $transport = ($input['include_transport'] ?? false) ? PaymentAmount::cents($fee->transport_fee) : 0;
        if (! empty($settings['invoice_tax_needs_review']) || (! empty($settings['invoice_tax_enabled']) && ($settings['tax_vat_percent'] ?? 0) <= 0)) {
            throw ValidationException::withMessages(['invoice_tax_enabled' => 'راجع اختيار تفعيل ضريبة الفواتير ونسبتها لهذا الفرع قبل الإصدار.']);
        }
        $taxBp = ! empty($settings['invoice_tax_enabled']) ? PaymentAmount::cents($settings['tax_vat_percent']) : 0;
        if ($tuition === null || $transport === null || $taxBp === null || $taxBp > 10000) {
            throw ValidationException::withMessages(['fee_structure_id' => 'بيانات المبالغ أو النسب في هيكل الرسوم غير صالحة.']);
        }
        $tax = intdiv(($tuition + $transport) * $taxBp + 5000, 10000);
        $gross = $tuition + $transport + $tax;
        return [
            'base_gross' => $gross, 'base_net' => $gross, 'discount' => 0, 'tax_cents' => $tax, 'tax_rate' => PaymentAmount::decimal($taxBp),
            'currency_code' => $fee->currency_code ?? $settings['default_currency'] ?? 'SDG',
            'due_date' => $input['due_date'] ?? now()->addDays(max(1, (int) ($settings['default_invoice_due_days'] ?? 30)))->toDateString(),
            'print_lines' => InvoicePrintMetadata::snapshotLines([
                'tuition' => PaymentAmount::decimal($tuition),
                'transport' => $transport ? PaymentAmount::decimal($transport) : null,
                'vat' => $tax ? PaymentAmount::decimal($tax) : null,
            ]),
        ];
    }

    public function replaceDraftItems(Request $request, int $id, AnnualInvoiceService $annual): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        if ($deny = $this->annualAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $input = $request->validate(array_replace(AnnualInvoiceService::itemRules(), ['items' => ['present', 'array', 'max:24']]));
        $res = $annual->replaceDraftItems((int) $invoice->branch_id, $id, (int) $request->attributes->get('erp_user')['id'], $input['items']);
        return $this->annualResponse($res);
    }

    public function setDraftDiscount(Request $request, int $id, AnnualInvoiceService $annual): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        if ($deny = $this->annualAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $input = $request->validate(AnnualInvoiceService::discountRules());
        $draft = $annual->setDraftDiscount((int) $invoice->branch_id, $id, (int) $request->attributes->get('erp_user')['id'], $input);
        return $this->annualResponse($draft);
    }

    public function postDraft(Request $request, int $id, AnnualInvoiceService $annual): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        if ($deny = $this->annualAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $actor = $request->attributes->get('erp_user');
        return $this->annualResponse($annual->postDraft((int) $invoice->branch_id, $id, (int) $actor['id'], $actor['name'] ?? null));
    }

    public function appendAnnualItem(Request $request, int $id, AnnualInvoiceService $annual): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        if ($deny = $this->annualAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $input = $request->validate([
            'label' => ['required', 'string', 'max:100'], 'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'reason' => ['required', 'string', 'max:255'], 'request_key' => ['required', 'uuid'],
        ]);
        $result = $annual->append((int) $invoice->branch_id, $id, (int) $request->attributes->get('erp_user')['id'], $input);
        return $this->annualResponse($result['invoice'], $result['created'] ? 201 : 200, ['item_id' => $result['item']->id]);
    }

    public function annualDuplicates(Request $request, AnnualInvoiceService $annual): JsonResponse
    {
        $branch = (int) $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id']])['branch_id'];
        if ($deny = $this->annualAccess($request, $branch)) {
            return $deny;
        }
        return response()->json($annual->duplicates($branch));
    }

    public function resolveAnnualDuplicate(Request $request, int $id, AnnualInvoiceService $annual): JsonResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        if ($deny = $this->annualAccess($request, (int) $invoice->branch_id)) {
            return $deny;
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $selected = $annual->resolveDuplicate((int) $invoice->branch_id, $id, (int) $request->attributes->get('erp_user')['id'], $input['reason']);
        return $this->annualResponse($selected);
    }

    private function annualAccess(Request $request, int $branch): ?JsonResponse
    {
        $actor = $request->attributes->get('erp_user');
        $assigned = $actor['branch_id'] ?? null;
        $explicit = $request->input('branch_id') ?? $request->header('X-Branch-Id');
        if (($explicit !== null && (int) $explicit !== $branch) || ($assigned !== null && (int) $assigned !== $branch)
            || ($assigned === null && ! in_array($actor['role'] ?? '', ['finance_manager', 'super_admin'], true))) {
            return response()->json(['message' => 'لا توجد صلاحية مالية لهذا الفرع.'], 403);
        }
        return null;
    }

    private function annualResponse(object $invoice, int $status = 200, array $extras = []): JsonResponse
    {
        $invoice = InvoicePrintMetadata::attach(collect([$invoice]))->first();
        return response()->json((array) $invoice + $extras, $status);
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
            'request_key' => ['nullable', 'uuid'],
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
            'invoice_tax_amount' => ['nullable', 'decimal:0,2', 'min:0'],
        ]);
        $result = $credits->issueNote($branch, $id, $input, (int) $request->attributes->get('erp_user')['id']);

        return response()->json(['data' => $result['data'], 'message' => 'تم إصدار الإشعار الدائن؛ لم تُصرف أموال.'], $result['created'] ? 201 : 200);
    }
}
