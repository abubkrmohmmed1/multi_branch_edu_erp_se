<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Final receipts remain in payments. Recorded but unconfirmed entries are not collections.
        Schema::create('pending_bank_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('payment_channel', 20);
            $table->string('reference_no', 64);
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'reference_no']);
        });

        Schema::table('bank_statements', function (Blueprint $table) {
            // No backfill: legacy rows did not record a currency or a verified confirmation.
            $table->string('currency_code', 3)->nullable();
            $table->string('bank_account_ref', 64)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('pending_bank_payments')->exists() || DB::table('bank_statements')->whereNotNull('currency_code')->exists()) {
            throw new RuntimeException('Cannot roll back staged or confirmed bank evidence. Restore from a verified backup or roll forward.');
        }
        Schema::table('bank_statements', fn (Blueprint $table) => $table->dropColumn([
            'currency_code', 'bank_account_ref', 'confirmed_at', 'confirmed_by',
        ]));
        Schema::dropIfExists('pending_bank_payments');
    }
};
