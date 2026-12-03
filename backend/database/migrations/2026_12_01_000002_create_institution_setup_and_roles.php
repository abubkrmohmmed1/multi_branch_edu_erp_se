<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institution_settings', function (Blueprint $table) {
            $table->id();
            $table->string('institution_name')->default('المؤسسة التعليمية');
            $table->boolean('setup_completed')->default(false);
            $table->json('core_features');
            $table->json('addon_features');
            $table->timestamps();
        });

        Schema::create('erp_roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('display_name_ar', 100);
            $table->string('display_name_en', 100);
            $table->enum('scope', ['global', 'branch', 'portal'])->default('branch');
            $table->json('permissions');
            $table->boolean('is_system')->default(true);
            $table->timestamps();
        });

        // Performance indexes for high-volume tables
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['branch_id', 'reference_no'], 'payments_branch_ref_idx');
        });
        Schema::table('students', function (Blueprint $table) {
            $table->index(['branch_id', 'guardian_id'], 'students_branch_guardian_idx');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['branch_id', 'academic_year', 'status'], 'invoices_branch_year_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_branch_year_status_idx');
        });
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex('students_branch_guardian_idx');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_branch_ref_idx');
        });
        Schema::dropIfExists('erp_roles');
        Schema::dropIfExists('institution_settings');
    }
};
