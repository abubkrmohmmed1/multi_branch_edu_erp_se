<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_learning_posts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $t->foreignId('source_item_id')->nullable()->unique()->constrained('academic_teacher_items')->restrictOnDelete();
            $t->string('kind', 12);
            $t->string('state', 16)->default('draft');
            $t->unsignedInteger('revision')->default(0);
            $t->string('title', 160);
            $t->text('body');
            $t->date('due_on')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name', 180)->nullable();
            $t->string('file_type', 64)->nullable();
            $t->unsignedInteger('file_size')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->index(['section_id', 'grade_subject_id', 'state', 'kind'], 'academic_learning_post_scope');
        });

        Schema::create('academic_homework_submissions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('post_id')->constrained('academic_learning_posts')->restrictOnDelete();
            $t->foreignId('enrollment_id')->constrained('academic_enrollments')->restrictOnDelete();
            $t->foreignId('placement_id')->constrained('academic_placements')->restrictOnDelete();
            $t->unsignedInteger('revision')->default(0);
            $t->text('response')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name', 180)->nullable();
            $t->string('file_type', 64)->nullable();
            $t->unsignedInteger('file_size')->nullable();
            $t->timestamp('submitted_at');
            $t->text('feedback')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['post_id', 'enrollment_id'], 'academic_homework_submission_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_homework_submissions');
        Schema::dropIfExists('academic_learning_posts');
    }
};
