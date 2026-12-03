<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('grade_level', 80);
            $table->string('subject_name', 120);
            $table->string('teacher_name', 120);
            $table->string('description')->nullable();
            $table->string('color_token', 24)->default('academic');
            $table->timestamps();

            $table->index(['branch_id', 'grade_level']);
        });

        Schema::create('lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('unit_name', 120)->default('الوحدة الأولى');
            $table->string('title', 180);
            $table->text('content_summary')->nullable();
            $table->unsignedSmallInteger('lesson_order')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lessons');
        Schema::dropIfExists('courses');
    }
};
