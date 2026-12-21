<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_teacher_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $table->foreignId('grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('title', 180)->nullable();
            $table->text('body')->nullable();
            $table->date('scheduled_on')->nullable();
            $table->decimal('max_score', 6, 2)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->string('question_type', 20)->nullable();
            $table->string('difficulty', 12)->nullable();
            $table->text('answer_key')->nullable();
            $table->timestamps();
            $table->index(['section_id', 'grade_subject_id', 'kind', 'id'], 'academic_teacher_item_scope');
        });
        Schema::create('academic_teacher_exam_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained('academic_teacher_items')->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->string('question_type', 20);
            $table->text('answer_key')->nullable();
            $table->decimal('marks', 6, 2);
            $table->timestamps();
            $table->index(['exam_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_teacher_exam_questions');
        Schema::dropIfExists('academic_teacher_items');
    }
};
