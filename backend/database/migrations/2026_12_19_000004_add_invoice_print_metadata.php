<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_print_contacts', function (Blueprint $table) {
            $table->string('scope', 40)->primary();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('profile');
            $table->timestamp('updated_at');
        });

        Schema::table('invoices', function (Blueprint $table) {
            // Immutable display snapshot for new invoices. No guessed backfill.
            $table->string('issued_by_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('issued_by_name');
        });

        Schema::dropIfExists('invoice_print_contacts');
    }
};
