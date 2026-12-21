<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_write_guard', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->unsignedInteger('revision')->default(0);
        });
        DB::table('academic_write_guard')->insert(['id' => 1]);

        Schema::create('academic_years', function (Blueprint $t) {
            $t->id();
            $t->string('name', 16)->unique();
        });
        Schema::create('academic_branch_years', function (Blueprint $t) {
            $t->id();
            $t->foreignId('year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('state', 12)->default('draft');
            $t->unique(['branch_id', 'year_id']);
        });
        Schema::create('academic_active_years', function (Blueprint $t) {
            $t->foreignId('branch_id')->primary()->constrained()->restrictOnDelete();
            $t->foreignId('branch_year_id')->unique()->constrained('academic_branch_years')->restrictOnDelete();
        });
        Schema::create('academic_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_year_id')->constrained('academic_branch_years')->restrictOnDelete();
            $t->string('name', 80);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unique(['branch_year_id', 'name']);
        });
        Schema::create('academic_sections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_year_id')->constrained('academic_branch_years')->restrictOnDelete();
            $t->foreignId('grade_id')->constrained('grade_levels')->restrictOnDelete();
            $t->string('name', 48);
            $t->boolean('archived')->default(false);
            $t->unique(['branch_year_id', 'grade_id', 'name']);
        });
        Schema::create('academic_enrollments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->restrictOnDelete();
            $t->foreignId('year_id')->constrained('academic_years')->restrictOnDelete();
            $t->unique(['student_id', 'year_id']);
        });
        Schema::create('academic_placements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrollment_id')->constrained('academic_enrollments')->restrictOnDelete();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('prior_id')->nullable()->constrained('academic_placements')->restrictOnDelete();
            $t->date('starts_on');
            $t->date('ends_before')->nullable();
            $t->string('state', 12); // planned, current, ended, cancelled
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['section_id', 'state']);
            $t->index(['enrollment_id', 'state']);
        });
        Schema::create('academic_current_placements', function (Blueprint $t) {
            $t->foreignId('student_id')->primary()->constrained()->restrictOnDelete();
            $t->foreignId('placement_id')->unique()->constrained('academic_placements')->restrictOnDelete();
        });
        Schema::create('academic_subjects', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
        });
        Schema::create('academic_grade_subjects', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_year_id')->constrained('academic_branch_years')->restrictOnDelete();
            $t->foreignId('grade_id')->constrained('grade_levels')->restrictOnDelete();
            $t->foreignId('subject_id')->constrained('academic_subjects')->restrictOnDelete();
            $t->unique(['branch_year_id', 'grade_id', 'subject_id']);
        });
        Schema::create('academic_teacher_branches', function (Blueprint $t) {
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->primary(['employee_id', 'branch_id']);
        });
        Schema::create('academic_teaching_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('grade_subject_id')->constrained('academic_grade_subjects')->restrictOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->date('starts_on');
            $t->date('ends_before');
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['section_id', 'grade_subject_id', 'employee_id'], 'academic_assignment_lookup');
        });
    }

    public function down(): void
    {
        foreach (['academic_teaching_assignments', 'academic_teacher_branches', 'academic_grade_subjects', 'academic_subjects', 'academic_current_placements', 'academic_placements', 'academic_enrollments', 'academic_sections', 'academic_periods', 'academic_active_years', 'academic_branch_years', 'academic_years', 'academic_write_guard'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
