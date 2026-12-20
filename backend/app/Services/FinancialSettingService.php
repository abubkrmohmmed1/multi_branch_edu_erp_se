<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class FinancialSettingService
{
    public const DEFAULTS = [
        'default_currency' => 'SDG',
        'active_academic_year' => '2026-2027',
        'default_invoice_due_days' => 30,
        'default_sibling_discount_percent' => 15.0,
        'tax_vat_percent' => 0.0,
        'late_fee_penalty_percent' => 0.0,
        'payroll_housing_allowance_percent' => 0.0,
        'payroll_transport_allowance_fixed' => 0.0,
        'payroll_social_insurance_percent' => 0.0,
        'payroll_income_tax_percent' => 0.0,
        'payroll_absence_day_deduction_percent' => 100.0,
        'payroll_working_days_per_month' => 30,
        'auto_deduct_absences_in_payroll' => true,
        'accepted_payment_channels' => ['cash', 'bankak', 'bank_transfer', 'cheque'],
        'bank_account_instructions' => null,
    ];

    public static function resolveForBranch(?int $branchId): array
    {
        $global = DB::table('financial_settings')->whereNull('branch_id')->first();
        $branchRow = $branchId !== null
            ? DB::table('financial_settings')->where('branch_id', $branchId)->first()
            : null;
        $branch = $branchId !== null ? DB::table('branches')->where('id', $branchId)->first() : null;
        $branchCurrency = $branch?->currency_code;

        $effective = self::DEFAULTS;
        $invoiceTaxChoice = isset($branch?->invoice_tax_enabled) ? (bool) $branch->invoice_tax_enabled : null;
        if ($branchCurrency) {
            $effective['default_currency'] = $branchCurrency;
        }

        foreach ([$global, $branchRow] as $row) {
            if (!$row) {
                continue;
            }
            $effective['default_currency'] = $row->default_currency ?? $effective['default_currency'];
            $effective['active_academic_year'] = $row->active_academic_year ?? $effective['active_academic_year'];
            $effective['default_invoice_due_days'] = (int) ($row->default_invoice_due_days ?? $effective['default_invoice_due_days']);
            $effective['default_sibling_discount_percent'] = (float) ($row->default_sibling_discount_percent ?? $effective['default_sibling_discount_percent']);
            $effective['tax_vat_percent'] = (float) ($row->tax_vat_percent ?? $effective['tax_vat_percent']);
            $effective['late_fee_penalty_percent'] = (float) ($row->late_fee_penalty_percent ?? $effective['late_fee_penalty_percent']);
            $effective['payroll_housing_allowance_percent'] = (float) ($row->payroll_housing_allowance_percent ?? 0);
            $effective['payroll_transport_allowance_fixed'] = (float) ($row->payroll_transport_allowance_fixed ?? 0);
            $effective['payroll_social_insurance_percent'] = (float) ($row->payroll_social_insurance_percent ?? 0);
            $effective['payroll_income_tax_percent'] = (float) ($row->payroll_income_tax_percent ?? 0);
            $effective['payroll_absence_day_deduction_percent'] = (float) ($row->payroll_absence_day_deduction_percent ?? 100);
            $effective['payroll_working_days_per_month'] = max(1, (int) ($row->payroll_working_days_per_month ?? 30));
            $effective['auto_deduct_absences_in_payroll'] = (bool) ($row->auto_deduct_absences_in_payroll ?? true);
            $effective['accepted_payment_channels'] = $row->accepted_payment_channels
                ? (json_decode($row->accepted_payment_channels, true) ?? $effective['accepted_payment_channels'])
                : $effective['accepted_payment_channels'];
            $effective['bank_account_instructions'] = $row->bank_account_instructions ?? $effective['bank_account_instructions'];
        }

        $effective['invoice_tax_enabled'] = $invoiceTaxChoice === true;
        $effective['invoice_tax_needs_review'] = $invoiceTaxChoice === null && $effective['tax_vat_percent'] > 0;
        if ($invoiceTaxChoice !== null) {
            $effective['tax_vat_percent'] = (float) ($branch->invoice_tax_percent ?? 0);
        }
        $effective['branch_id'] = $branchId;
        $effective['has_branch_override'] = $branchRow !== null;

        return $effective;
    }
    /** Change only branch tax policy. It does not update historical settings, documents or entries. */
    public static function saveInvoiceTaxPolicy(int $branchId, bool $enabled, string $rate, int $actor): void
    {
        DB::transaction(function () use ($branchId, $enabled, $rate, $actor) {
            $branch = DB::table('branches')->where('id', $branchId)->lockForUpdate()->first();
            abort_unless($branch, 404);
            if ($enabled && ($rate <= 0 || $rate > 50)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['tax_vat_percent' => 'حدد النسبة المعتمدة لهذا الفرع قبل التفعيل.']);
            }
            DB::table('branches')->where('id', $branchId)->update(['invoice_tax_enabled' => $enabled, 'invoice_tax_percent' => $rate, 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['branch_id' => $branchId, 'user_id' => $actor, 'action' => 'invoice_tax_policy_updated',
                'entity_type' => 'branch', 'entity_id' => $branchId, 'payload' => json_encode(['enabled' => $enabled, 'rate' => $rate], JSON_THROW_ON_ERROR),
                'created_at' => now()]);
        }, 3);
    }
}
