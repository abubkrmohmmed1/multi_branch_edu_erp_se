<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_invoice_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('student_id')->constrained('students');
            $table->string('academic_year', 16);
            $table->foreignId('invoice_id')->nullable()->unique()->constrained('invoices');
            $table->unique(['branch_id', 'student_id', 'academic_year'], 'annual_invoice_student_year_unique');
        });
        Schema::create('annual_invoice_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->uuid('request_key');
            $table->string('payload_hash', 64);
            $table->unique(['branch_id', 'request_key']);
        });
        Schema::create('annual_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->string('label', 100);
            $table->decimal('amount', 12, 2);
            $table->string('kind', 16); // draft, initial, addition
            $table->foreignId('move_id')->nullable()->constrained('account_moves');
            $table->uuid('request_key')->nullable();
            $table->string('reason', 255)->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('created_at');
            $table->unique(['branch_id', 'request_key']);
            $table->index(['invoice_id', 'kind']);
        });
    }

    public function down(): void
    {
        if (DB::table('annual_invoice_items')->exists() || DB::table('annual_invoice_requests')->exists() || DB::table('annual_invoice_slots')->exists()) {
            throw new RuntimeException('Cannot discard recorded annual invoice decisions or charges. Roll forward.');
        }
        Schema::dropIfExists('annual_invoice_items');
        Schema::dropIfExists('annual_invoice_requests');
        Schema::dropIfExists('annual_invoice_slots');
    }
};
