<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->decimal('opening_balance', 12, 2)->default(0)->after('sibling_discount_percent');
        });

        // Fiscal Year Closing & Balance Carry-Forward
        Schema::create('fiscal_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('closed_year', 16);
            $table->string('next_year', 16);
            $table->unsignedInteger('students_carried_count')->default(0);
            $table->decimal('total_carried_balance', 14, 2)->default(0);
            $table->timestamp('closed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['branch_id', 'closed_year']);
        });

        // Payroll Runs & Items
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('payroll_month', 7); // YYYY-MM
            $table->decimal('total_gross', 14, 2)->default(0);
            $table->decimal('total_deductions', 14, 2)->default(0);
            $table->decimal('total_net', 14, 2)->default(0);
            $table->string('currency_code', 3)->default('SDG');
            $table->enum('status', ['draft', 'approved', 'paid'])->default('approved');
            $table->timestamps();

            $table->unique(['branch_id', 'payroll_month']);
        });

        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->decimal('basic_salary', 12, 2);
            $table->decimal('allowances', 12, 2)->default(0);
            $table->decimal('deductions', 12, 2)->default(0);
            $table->decimal('net_salary', 12, 2);
            $table->timestamps();
        });

        // Inventory & Personal Asset Custody
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('sku', 32)->unique();
            $table->string('name', 150);
            $table->enum('category', ['books', 'uniform', 'supplies'])->default('books');
            $table->unsignedInteger('quantity_on_hand')->default(0);
            $table->unsignedInteger('min_threshold')->default(10);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->string('currency_code', 3)->default('SDG');
            $table->timestamps();
        });

        Schema::create('asset_custodies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('asset_tag', 32)->unique();
            $table->string('asset_name', 150);
            $table->date('assigned_date');
            $table->date('returned_date')->nullable();
            $table->enum('status', ['assigned', 'returned'])->default('assigned');
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_custodies');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('fiscal_closings');
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('opening_balance');
        });
    }
};
