<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_exam_rounds', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('period_id')->constrained('academic_periods')->restrictOnDelete();
            $t->string('name', 100);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unsignedInteger('revision')->default(0);
            $t->timestamp('published_at')->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['period_id', 'name']);
        });

        Schema::create('academic_exam_round_subjects', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('round_id')->constrained('academic_exam_rounds')->restrictOnDelete();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $t->unique(['round_id', 'section_id', 'grade_subject_id'], 'academic_result_round_subject_scope');
        });

        Schema::create('academic_result_assessments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('round_id')->constrained('academic_exam_rounds')->restrictOnDelete();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $t->foreignId('source_item_id')->nullable()->unique()->constrained('academic_teacher_items')->restrictOnDelete();
            $t->string('title', 150);
            $t->date('assessed_on');
            $t->unsignedInteger('max_hundredths');
            $t->string('state', 16)->default('draft');
            $t->unsignedInteger('revision')->default(0);
            $t->text('review_note')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['section_id', 'grade_subject_id', 'round_id'], 'academic_result_assessment_scope');
        });

        Schema::create('academic_result_marks', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('assessment_id')->constrained('academic_result_assessments')->restrictOnDelete();
            $t->foreignId('placement_id')->constrained('academic_placements')->restrictOnDelete();
            $t->foreignId('enrollment_id')->constrained('academic_enrollments')->restrictOnDelete();
            $t->string('status', 16);
            $t->unsignedInteger('score_hundredths')->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['assessment_id', 'enrollment_id'], 'academic_result_mark_enrollment');
            $t->index(['enrollment_id', 'assessment_id'], 'academic_result_mark_portal');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_result_marks');
        Schema::dropIfExists('academic_result_assessments');
        Schema::dropIfExists('academic_exam_round_subjects');
        Schema::dropIfExists('academic_exam_rounds');
    }
};
