<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->unique()->constrained('branches')->cascadeOnDelete();
            $table->string('default_currency', 3)->default('SDG');
            $table->string('active_academic_year', 16)->default('2026-2027');
            $table->unsignedSmallInteger('default_invoice_due_days')->default(30);
            $table->decimal('default_sibling_discount_percent', 5, 2)->default(15.00);
            $table->decimal('tax_vat_percent', 5, 2)->default(0.00);
            $table->decimal('late_fee_penalty_percent', 5, 2)->default(0.00);

            // Payroll Rules
            $table->decimal('payroll_housing_allowance_percent', 5, 2)->default(0.00);
            $table->decimal('payroll_transport_allowance_fixed', 12, 2)->default(0.00);
            $table->decimal('payroll_social_insurance_percent', 5, 2)->default(0.00);
            $table->decimal('payroll_income_tax_percent', 5, 2)->default(0.00);
            $table->decimal('payroll_absence_day_deduction_percent', 5, 2)->default(100.00);
            $table->unsignedTinyInteger('payroll_working_days_per_month')->default(30);
            $table->boolean('auto_deduct_absences_in_payroll')->default(true);

            // Payment Instructions
            $table->json('accepted_payment_channels')->nullable();
            $table->text('bank_account_instructions')->nullable();
            $table->timestamps();
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->decimal('housing_allowance', 12, 2)->default(0)->after('basic_salary');
            $table->decimal('transport_allowance', 12, 2)->default(0)->after('housing_allowance');
            $table->decimal('social_insurance_deduction', 12, 2)->default(0)->after('allowances');
            $table->decimal('tax_deduction', 12, 2)->default(0)->after('social_insurance_deduction');
            $table->unsignedSmallInteger('absence_days')->default(0)->after('tax_deduction');
            $table->decimal('absence_deduction', 12, 2)->default(0)->after('absence_days');
        });

        // Grant stakeholder reports permission to existing accountant & hr_officer installations
        foreach (['accountant', 'hr_officer'] as $roleCode) {
            $role = DB::table('erp_roles')->where('code', $roleCode)->first();
            if ($role) {
                $perms = json_decode($role->permissions, true) ?? [];
                if (!in_array('reports.view', $perms, true)) {
                    $perms[] = 'reports.view';
                    DB::table('erp_roles')->where('id', $role->id)->update([
                        'permissions' => json_encode(array_values(array_unique($perms))),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn([
                'housing_allowance',
                'transport_allowance',
                'social_insurance_deduction',
                'tax_deduction',
                'absence_days',
                'absence_deduction',
            ]);
        });
        Schema::dropIfExists('financial_settings');
    }
};
