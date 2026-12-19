<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_period_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->date('locked_through');
            $table->unsignedBigInteger('approved_by');
            $table->string('reason');
            $table->timestamp('created_at');
            $table->unique(['branch_id', 'locked_through']);
        });

        Schema::create('invoice_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->unsignedBigInteger('move_id')->unique();
            $table->unsignedBigInteger('original_move_id');
            $table->string('request_key', 36);
            $table->string('credit_number', 32)->unique();
            $table->string('currency_code', 3);
            $table->decimal('amount', 12, 2);
            $table->decimal('receivable_credit_amount', 12, 2);
            $table->decimal('student_credit_amount', 12, 2);
            $table->unsignedBigInteger('approved_by');
            $table->string('reason');
            $table->timestamp('created_at');
            $table->unique(['branch_id', 'request_key']);
        });

        Schema::create('student_credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->string('source_type', 25);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('source_invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->unsignedBigInteger('move_id');
            $table->decimal('amount', 12, 2);
            $table->decimal('available_amount', 12, 2);
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->unique(['source_type', 'source_id']);
            $table->index(['branch_id', 'student_id', 'currency_code']);
        });

        Schema::create('student_credit_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('credit_entry_id')->constrained('student_credit_entries')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->unsignedBigInteger('move_id')->unique();
            $table->string('request_key', 36);
            $table->decimal('amount', 12, 2);
            $table->unsignedBigInteger('approved_by');
            $table->string('reason');
            $table->timestamp('created_at');
            $table->unique(['branch_id', 'request_key']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('billing_kind', 20)->default('standard');
            $table->string('billing_reason')->nullable();
            $table->string('billing_request_key', 36)->nullable();
            $table->unique(['branch_id', 'billing_request_key']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('applied_amount', 12, 2)->nullable();
            $table->unsignedBigInteger('move_id')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['financial_period_locks', 'invoice_credit_notes', 'student_credit_entries', 'student_credit_allocations'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Cannot discard recorded financial controls or corrections. Roll forward.');
            }
        }
        if (DB::table('payments')->whereNotNull('move_id')->exists()) {
            throw new RuntimeException('Cannot discard links to newly posted payments. Roll forward.');
        }
        if (DB::table('invoices')->where('billing_kind', 'additional_fee')->exists()) {
            throw new RuntimeException('Cannot discard recorded additional fee evidence. Roll forward.');
        }
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['branch_id', 'billing_request_key']);
            $table->dropColumn(['billing_kind', 'billing_reason', 'billing_request_key']);
        });
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn(['applied_amount', 'move_id']));
        Schema::dropIfExists('student_credit_allocations');
        Schema::dropIfExists('student_credit_entries');
        Schema::dropIfExists('invoice_credit_notes');
        Schema::dropIfExists('financial_period_locks');
    }
};
