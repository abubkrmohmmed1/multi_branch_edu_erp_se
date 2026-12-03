<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Invoices & Installment Payments
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('invoice_number', 32)->unique();
            $table->string('academic_year', 16)->default('2026-2027');
            $table->decimal('gross_amount', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->string('currency_code', 3)->default('SDG');
            $table->enum('status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $table->date('due_date')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('receipt_number', 32)->unique();
            $table->decimal('amount', 12, 2);
            $table->enum('payment_channel', ['cash', 'bankak', 'bank_transfer', 'cheque'])->default('cash');
            $table->string('reference_no', 64)->nullable()->index();
            $table->timestamp('paid_at')->useCurrent();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // Daily Attendance Tracking
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('attendance_date');
            $table->enum('status', ['present', 'absent', 'late', 'excused'])->default('present');
            $table->boolean('parent_notified')->default(false);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'attendance_date']);
            $table->index(['branch_id', 'attendance_date']);
        });

        // Conflict-Free Timetabling
        Schema::create('timetable_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('grade_level', 80);
            $table->enum('day_of_week', ['sun', 'mon', 'tue', 'wed', 'thu']);
            $table->unsignedTinyInteger('period_number');
            $table->string('subject_name', 100);
            $table->string('teacher_name', 120);
            $table->string('room_name', 60);
            $table->timestamps();

            $table->unique(['branch_id', 'day_of_week', 'period_number', 'teacher_name'], 'tt_teacher_unique');
            $table->unique(['branch_id', 'day_of_week', 'period_number', 'room_name'], 'tt_room_unique');
            $table->unique(['branch_id', 'grade_level', 'day_of_week', 'period_number'], 'tt_grade_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timetable_slots');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
    }
};
