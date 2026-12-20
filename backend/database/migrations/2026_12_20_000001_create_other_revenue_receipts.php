<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('other_revenue_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('name_key', 160)->unique();
            $table->boolean('is_external')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('other_revenue_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained('other_revenue_categories')->restrictOnDelete();
            $table->string('channel', 10);
            $table->date('received_on');
            $table->string('currency_code', 3);
            $table->unsignedBigInteger('amount_cents');
            $table->string('source', 180);
            $table->string('reference_no', 64);
            $table->string('document_reference', 100)->nullable();
            $table->string('active_reference_key', 64)->nullable();
            $table->uuid('request_key');
            $table->string('state', 12)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('created_by_name');
            $table->string('posted_by_name')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->string('receipt_number', 40)->nullable()->unique();
            $table->foreignId('move_id')->nullable()->unique()->constrained('account_moves')->restrictOnDelete();
            $table->foreignId('bank_statement_id')->nullable()->unique()->constrained('bank_statements')->restrictOnDelete();
            $table->foreignId('discarded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('discarded_at')->nullable();
            $table->string('discard_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'created_by', 'request_key'], 'other_revenue_request_unique');
            $table->unique(['branch_id', 'channel', 'active_reference_key'], 'other_revenue_reference_unique');
            $table->index(['branch_id', 'state', 'received_on'], 'other_revenue_branch_state_date');
        });

        // Private, bounded evidence kept with the tenant database and its backups.
        Schema::create('other_revenue_evidence', function (Blueprint $table) {
            $table->foreignId('receipt_id')->primary()->constrained('other_revenue_receipts')->restrictOnDelete();
            $table->string('mime_type', 40);
            $table->longText('content_base64');
        });
    }

    public function down(): void
    {
        if (DB::table('other_revenue_receipts')->exists() || DB::table('other_revenue_categories')->exists()) {
            throw new RuntimeException('Cannot roll back other revenue financial records. Roll forward or restore a verified backup.');
        }
        Schema::dropIfExists('other_revenue_evidence');
        Schema::dropIfExists('other_revenue_receipts');
        Schema::dropIfExists('other_revenue_categories');
    }
};
