<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('name_key', 160);
            $table->timestamps();
            $table->unique(['branch_id', 'name_key']);
        });
        Schema::create('operating_expense_evidence', function (Blueprint $table) {
            $table->id();
            $table->string('mime_type', 40);
            $table->longText('content_base64');
        });
        Schema::create('operating_expense_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('vendor_id')->constrained('operating_vendors')->restrictOnDelete();
            $table->string('kind', 10);
            $table->string('state', 20)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('request_key');
            $table->string('source_ref', 80);
            $table->string('active_source_key', 80)->nullable();
            $table->string('category', 100);
            $table->date('document_on');
            $table->date('posting_on');
            $table->date('due_on')->nullable();
            $table->string('currency_code', 3);
            $table->unsignedBigInteger('total_cents');
            $table->string('voucher_channel', 8)->nullable();
            $table->string('voucher_payment_ref', 80)->nullable();
            $table->foreignId('evidence_id')->nullable()->constrained('operating_expense_evidence')->restrictOnDelete();
            $table->foreignId('move_id')->nullable()->unique()->constrained('account_moves')->restrictOnDelete();
            $table->foreignId('reversal_move_id')->nullable()->unique()->constrained('account_moves')->restrictOnDelete();
            $table->date('reversed_on')->nullable();
            $table->string('reversal_reason', 255)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'vendor_id', 'active_source_key'], 'expenses_source_unique');
            $table->unique(['branch_id', 'created_by', 'request_key'], 'expenses_document_request_unique');
            $table->index(['branch_id', 'kind', 'state', 'due_on'], 'expenses_branch_open_due');
        });
        Schema::create('operating_expense_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('operating_expense_documents')->restrictOnDelete();
            $table->string('description', 160);
            $table->unsignedSmallInteger('quantity');
            $table->unsignedBigInteger('unit_cents');
        });
        Schema::create('operating_bank_debits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('reference_no', 80);
            $table->string('reference_key', 80)->nullable();
            $table->string('bank_account_label', 100);
            $table->date('debited_on');
            $table->string('currency_code', 3);
            $table->unsignedBigInteger('amount_cents');
            $table->foreignId('evidence_id')->constrained('operating_expense_evidence')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('discarded_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'reference_key'], 'expenses_bank_reference');
        });
        Schema::create('operating_expense_disbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('operating_expense_documents')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency_code', 3);
            $table->string('channel', 8);
            $table->date('recorded_on');
            $table->date('confirmed_on')->nullable();
            $table->string('reference_no', 80);
            $table->string('active_ref_key', 80)->nullable();
            $table->uuid('request_key');
            $table->string('state', 12);
            $table->foreignId('evidence_id')->nullable()->constrained('operating_expense_evidence')->restrictOnDelete();
            $table->foreignId('bank_debit_id')->nullable()->unique()->constrained('operating_bank_debits')->restrictOnDelete();
            $table->foreignId('move_id')->nullable()->unique()->constrained('account_moves')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'channel', 'active_ref_key'], 'expenses_payment_reference_unique');
            $table->unique(['document_id', 'request_key'], 'expenses_payment_request_unique');
            $table->index(['document_id', 'state']);
        });
    }

    public function down(): void
    {
        if (DB::table('operating_expense_documents')->exists() || DB::table('operating_bank_debits')->exists() || DB::table('operating_vendors')->exists()) {
            throw new RuntimeException('Cannot remove operating expense records. Roll forward or restore a verified backup.');
        }
        foreach (['disbursements', 'items', 'documents'] as $table) {
            Schema::dropIfExists('operating_expense_'.$table);
        }
        Schema::dropIfExists('operating_bank_debits');
        Schema::dropIfExists('operating_expense_evidence');
        Schema::dropIfExists('operating_vendors');
    }
};
