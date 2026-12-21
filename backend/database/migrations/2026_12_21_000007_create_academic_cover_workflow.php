<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_cover_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('branch_year_id')->constrained('academic_branch_years')->restrictOnDelete();
            $t->foreignId('from_employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignId('to_employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignId('first_slot_id')->constrained('academic_timetable_slots')->restrictOnDelete();
            $t->date('first_date');
            $t->foreignId('second_slot_id')->nullable()->constrained('academic_timetable_slots')->restrictOnDelete();
            $t->date('second_date')->nullable();
            $t->string('kind', 8);
            $t->string('state', 20)->default('pending');
            $t->unsignedInteger('revision')->default(0);
            $t->string('note', 320)->nullable();
            $t->string('resolution_note', 320)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['from_employee_id', 'state']);
            $t->index(['to_employee_id', 'state']);
            $t->index(['branch_year_id', 'state']);
        });

        Schema::create('academic_occurrence_overrides', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('request_id')->constrained('academic_cover_requests')->restrictOnDelete();
            $t->foreignId('slot_id')->constrained('academic_timetable_slots')->restrictOnDelete();
            $t->date('lesson_date');
            $t->foreignId('effective_employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignId('effective_grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['slot_id', 'lesson_date'], 'academic_override_occurrence');
            $t->index(['effective_employee_id', 'lesson_date'], 'academic_override_teacher_date');
        });

        Schema::create('academic_cover_lesson_sessions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('request_id')->constrained('academic_cover_requests')->restrictOnDelete();
            $t->foreignId('slot_id')->constrained('academic_timetable_slots')->restrictOnDelete();
            $t->date('lesson_date');
            $t->unique(['request_id', 'slot_id', 'lesson_date'], 'academic_cover_lesson_key');
            $t->unsignedInteger('revision')->default(0);
            $t->string('title', 160);
            $t->text('notes')->nullable();
            $t->string('state', 10)->default('planned');
            $t->foreignId('actual_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_cover_lesson_sessions');
        Schema::dropIfExists('academic_occurrence_overrides');
        Schema::dropIfExists('academic_cover_requests');
    }
};
