<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('other_revenue_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained('other_revenue_receipts')->restrictOnDelete();
            $table->string('kind', 20);
            $table->date('effective_on');
            $table->foreignId('from_category_id')->constrained('other_revenue_categories')->restrictOnDelete();
            $table->foreignId('to_category_id')->nullable()->constrained('other_revenue_categories')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->uuid('request_key');
            $table->string('reason', 255);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->string('approver_name');
            $table->foreignId('move_id')->nullable()->unique()->constrained('account_moves')->restrictOnDelete();
            $table->foreignId('reversal_receipt_id')->nullable()->unique()->constrained('other_revenue_receipts')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['receipt_id', 'request_key'], 'other_revenue_correction_request_unique');
            $table->index(['receipt_id', 'id']);
            $table->index('effective_on');
        });
    }

    public function down(): void
    {
        if (DB::table('other_revenue_corrections')->exists()) {
            throw new RuntimeException('Cannot remove the other revenue correction trail. Roll forward or restore a verified backup.');
        }
        Schema::dropIfExists('other_revenue_corrections');
    }
};
