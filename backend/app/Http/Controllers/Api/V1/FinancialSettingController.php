<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FinancialSettingService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinancialSettingController extends Controller
{
    use EnforcesBranchIsolation;

    public function show(Request $request): JsonResponse
    {
        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId === null && $request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
        }

        return response()->json([
            'settings' => FinancialSettingService::resolveForBranch($branchId),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $isGlobalScope = ($erpUser['role'] ?? '') === 'super_admin' || ($erpUser['branch_id'] ?? null) === null;

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'default_currency' => ['required', 'string', 'size:3'],
            'active_academic_year' => ['required', 'string', 'max:16'],
            'default_invoice_due_days' => ['required', 'integer', 'min:1', 'max:365'],
            'default_sibling_discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax_vat_percent' => ['required', 'numeric', 'min:0', 'max:50', 'decimal:0,2'],
            'invoice_tax_enabled' => ['sometimes', 'required', 'boolean'],
            'late_fee_penalty_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'payroll_housing_allowance_percent' => ['required', 'numeric', 'min:0', 'max:200'],
            'payroll_transport_allowance_fixed' => ['required', 'numeric', 'min:0'],
            'payroll_social_insurance_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'payroll_income_tax_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'payroll_absence_day_deduction_percent' => ['required', 'numeric', 'min:0', 'max:200'],
            'payroll_working_days_per_month' => ['required', 'integer', 'min:15', 'max:31'],
            'auto_deduct_absences_in_payroll' => ['required', 'boolean'],
            'accepted_payment_channels' => ['nullable', 'array'],
            'accepted_payment_channels.*' => ['string', 'in:cash,bankak,bank_transfer,cheque'],
            'bank_account_instructions' => ['nullable', 'string', 'max:500'],
        ]);

        $targetBranchId = $validated['branch_id'] ?? null;
        if ($targetBranchId !== null) {
            if ($deny = $this->assertBranchAccess($request, (int) $targetBranchId)) {
                return $deny;
            }
        } elseif (!$isGlobalScope) {
            // Branch-scoped accountant/staff updates their own branch settings automatically
            $targetBranchId = (int) $erpUser['branch_id'];
        }

        $channels = !empty($validated['accepted_payment_channels'])
            ? array_values(array_unique($validated['accepted_payment_channels']))
            : ['cash', 'bankak', 'bank_transfer', 'cheque'];

        $payload = [
            'default_currency' => strtoupper($validated['default_currency']),
            'active_academic_year' => $validated['active_academic_year'],
            'default_invoice_due_days' => $validated['default_invoice_due_days'],
            'default_sibling_discount_percent' => $validated['default_sibling_discount_percent'],
            'tax_vat_percent' => $validated['tax_vat_percent'],
            'late_fee_penalty_percent' => $validated['late_fee_penalty_percent'],
            'payroll_housing_allowance_percent' => $validated['payroll_housing_allowance_percent'],
            'payroll_transport_allowance_fixed' => $validated['payroll_transport_allowance_fixed'],
            'payroll_social_insurance_percent' => $validated['payroll_social_insurance_percent'],
            'payroll_income_tax_percent' => $validated['payroll_income_tax_percent'],
            'payroll_absence_day_deduction_percent' => $validated['payroll_absence_day_deduction_percent'],
            'payroll_working_days_per_month' => $validated['payroll_working_days_per_month'],
            'auto_deduct_absences_in_payroll' => (bool) $validated['auto_deduct_absences_in_payroll'],
            'accepted_payment_channels' => json_encode($channels),
            'bank_account_instructions' => $validated['bank_account_instructions'] ?? null,
            'updated_at' => now(),
        ];

        $existingQuery = DB::table('financial_settings');
        $targetBranchId === null
            ? $existingQuery->whereNull('branch_id')
            : $existingQuery->where('branch_id', $targetBranchId);
        $existing = $existingQuery->first();
        $taxChoiceProvided = array_key_exists('invoice_tax_enabled', $validated);
        if ($taxChoiceProvided) {
            abort_unless(in_array($erpUser['role'] ?? '', ['super_admin', 'finance_manager'], true), 403);
            if ($targetBranchId === null || ($validated['invoice_tax_enabled'] && (float) $validated['tax_vat_percent'] <= 0)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['invoice_tax_enabled' => 'حدد فرعاً ونسبة ضريبة موجبة قبل التفعيل.']);
            }
        }
        DB::transaction(function () use ($existing, $payload, $targetBranchId, $erpUser, $taxChoiceProvided, $validated) {
            if ($taxChoiceProvided) {
                FinancialSettingService::saveInvoiceTaxPolicy((int) $targetBranchId, (bool) $validated['invoice_tax_enabled'],
                    (string) $validated['tax_vat_percent'], (int) $erpUser['id']);
            }
            if ($existing) {
                DB::table('financial_settings')->where('id', $existing->id)->update($payload);
            } else {
                DB::table('financial_settings')->insert([
                    ...$payload,
                    'branch_id' => $targetBranchId,
                    'created_at' => now(),
                ]);
            }

            DB::table('audit_logs')->insert([
                'branch_id' => $targetBranchId,
                'user_id' => $erpUser['id'] ?? null,
                'action' => 'financial_settings_updated',
                'entity_type' => 'financial_setting',
                'entity_id' => $targetBranchId ?? 0,
                'payload' => json_encode(['currency' => $payload['default_currency'], 'year' => $payload['active_academic_year'], 'tax_vat_percent' => $payload['tax_vat_percent']], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        }, 3);

        return response()->json([
            'message' => 'تم حفظ الإعدادات المالية وسياسة احتساب الرواتب والفواتير بنجاح.',
            'settings' => FinancialSettingService::resolveForBranch($targetBranchId),
        ]);
    }
}
