<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_settings', function (Blueprint $table) {
            $table->text('logo_url')->nullable()->after('institution_name');
            $table->string('exam_header_subtitle', 200)->nullable()->after('logo_url');
        });

        Schema::create('employee_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('attendance_date');
            $table->string('check_in_at', 10)->nullable();
            $table->string('check_out_at', 10)->nullable();
            $table->enum('status', ['present', 'absent', 'late', 'excused', 'on_leave'])->default('present');
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date'], 'emp_att_unique');
            $table->index(['branch_id', 'attendance_date'], 'emp_att_branch_date_idx');
        });

        Schema::table('exams', function (Blueprint $table) {
            $table->string('subject_name', 100)->nullable()->after('title');
            $table->date('exam_date')->nullable()->after('grade_level');
            $table->unsignedSmallInteger('duration_minutes')->default(90)->after('exam_date');
            $table->unsignedBigInteger('created_by_user_id')->nullable()->after('max_score');
            $table->boolean('allow_exam_office_print')->default(false)->after('created_by_user_id');
            $table->text('teacher_notes')->nullable()->after('allow_exam_office_print');
        });

        Schema::create('exam_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->unsignedInteger('question_order')->default(1);
            $table->enum('question_type', ['mcq', 'true_false', 'short_answer', 'essay', 'matching']);
            $table->string('section_title', 120)->nullable();
            $table->text('question_text');
            $table->json('options')->nullable();
            $table->text('correct_answer')->nullable();
            $table->decimal('marks', 6, 2)->default(2.00);
            $table->unsignedTinyInteger('lines_count')->default(3);
            $table->timestamps();

            $table->index(['exam_id', 'question_order'], 'exam_questions_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_questions');
        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn([
                'subject_name',
                'exam_date',
                'duration_minutes',
                'created_by_user_id',
                'allow_exam_office_print',
                'teacher_notes',
            ]);
        });
        Schema::dropIfExists('employee_attendances');
        Schema::table('institution_settings', function (Blueprint $table) {
            $table->dropColumn(['logo_url', 'exam_header_subtitle']);
        });
    }
};
