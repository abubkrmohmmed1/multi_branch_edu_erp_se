<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['branch_id', 'id'], 'invoice_register_branch_order_idx');
            $table->index(['student_id', 'branch_id', 'id'], 'invoice_register_student_idx');
        });
        Schema::table('payments', fn (Blueprint $table) => $table->index(['invoice_id', 'branch_id', 'id'], 'invoice_detail_payments_idx'));
        Schema::table('pending_bank_payments', fn (Blueprint $table) => $table->index(['invoice_id', 'branch_id', 'payment_id', 'cancelled_at'], 'invoice_detail_pending_idx'));
        Schema::table('payment_notices', fn (Blueprint $table) => $table->index(['invoice_id', 'branch_id', 'status'], 'invoice_detail_notices_idx'));
        Schema::table('invoice_credit_notes', fn (Blueprint $table) => $table->index(['invoice_id', 'branch_id', 'id'], 'invoice_detail_credits_idx'));
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite's default LIKE uses NOCASE; the existing binary unique indexes cannot serve prefix LIKE.
            DB::statement('CREATE INDEX invoice_register_number_ci_idx ON invoices(invoice_number COLLATE NOCASE)');
            DB::statement('CREATE INDEX invoice_register_code_ci_idx ON students(academic_code COLLATE NOCASE)');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS invoice_register_number_ci_idx');
            DB::statement('DROP INDEX IF EXISTS invoice_register_code_ci_idx');
        }
        Schema::table('invoice_credit_notes', fn (Blueprint $table) => $table->dropIndex('invoice_detail_credits_idx'));
        Schema::table('payment_notices', fn (Blueprint $table) => $table->dropIndex('invoice_detail_notices_idx'));
        Schema::table('pending_bank_payments', fn (Blueprint $table) => $table->dropIndex('invoice_detail_pending_idx'));
        Schema::table('payments', fn (Blueprint $table) => $table->dropIndex('invoice_detail_payments_idx'));
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoice_register_branch_order_idx');
            $table->dropIndex('invoice_register_student_idx');
        });
    }
};
