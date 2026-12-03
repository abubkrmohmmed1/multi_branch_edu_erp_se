<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bank Reconciliation
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('bank_name', 100);
            $table->string('reference_no', 64)->index();
            $table->decimal('amount', 12, 2);
            $table->date('transaction_date');
            $table->foreignId('matched_payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->enum('match_status', ['matched', 'unmatched', 'amount_mismatch'])->default('unmatched');
            $table->timestamps();

            $table->index(['branch_id', 'match_status']);
        });

        // Exams & Grading
        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('title', 150);
            $table->string('academic_year', 16)->default('2026-2027');
            $table->string('grade_level', 80);
            $table->decimal('max_score', 6, 2)->default(100.00);
            $table->timestamps();
        });

        Schema::create('exam_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('subject_name', 100);
            $table->decimal('score', 6, 2);
            $table->string('grade_letter', 30);
            $table->timestamps();

            $table->unique(['exam_id', 'student_id', 'subject_name'], 'exam_student_subject_unique');
        });

        // HR Employee Files & Contracts
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('employee_code', 32)->unique();
            $table->string('full_name', 150);
            $table->string('job_title', 100);
            $table->enum('contract_type', ['full_time', 'part_time', 'contract'])->default('full_time');
            $table->decimal('basic_salary', 12, 2);
            $table->string('currency_code', 3)->default('SDG');
            $table->date('hire_date');
            $table->enum('status', ['active', 'on_leave', 'terminated'])->default('active');
            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
        Schema::dropIfExists('exam_grades');
        Schema::dropIfExists('exams');
        Schema::dropIfExists('bank_statements');
    }
};
