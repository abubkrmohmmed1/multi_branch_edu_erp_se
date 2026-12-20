<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('cash_request_key')->nullable();
            $table->unique(['branch_id', 'cash_request_key'], 'payments_cash_request_unique');
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('invoice_tax_enabled')->nullable();
            $table->decimal('invoice_tax_percent', 5, 2)->nullable();
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->decimal('invoice_tax_amount', 12, 2)->nullable());
        Schema::table('invoice_credit_notes', fn (Blueprint $table) => $table->decimal('invoice_tax_amount', 12, 2)->nullable());
        Schema::table('payroll_runs', fn (Blueprint $table) => $table->date('accounting_on')->nullable());
    }

    public function down(): void
    {
        // These fields identify live accounting controls; destructive rollback would lose that evidence.
        throw new RuntimeException('Restore a verified backup or roll forward; do not remove finance posting metadata.');
    }
};
