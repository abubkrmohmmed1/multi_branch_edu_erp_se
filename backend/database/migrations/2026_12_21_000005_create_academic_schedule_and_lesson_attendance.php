<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_timetable_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teaching_assignment_id')->constrained('academic_teaching_assignments')->restrictOnDelete();
            $table->unsignedTinyInteger('weekday'); // ISO weekday: 1 Monday, 7 Sunday
            $table->unsignedTinyInteger('period_number');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('room', 60)->nullable();
            $table->string('room_key', 60)->nullable();
            $table->date('starts_on');
            $table->date('ends_before'); // Exclusive; can be shortened without deleting held lessons.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['weekday', 'starts_on', 'ends_before'], 'academic_slot_dates');
        });
        Schema::create('academic_lesson_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('slot_id')->constrained('academic_timetable_slots')->restrictOnDelete();
            $table->date('lesson_date');
            $table->unsignedInteger('revision')->default(0);
            $table->string('title', 160);
            $table->text('notes')->nullable();
            $table->string('state', 10)->default('planned');
            $table->foreignId('actual_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['slot_id', 'lesson_date'], 'academic_lesson_date');
        });
        Schema::create('academic_attendance_duties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_before');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['section_id', 'starts_on', 'ends_before'], 'academic_attendance_duty_section');
            $table->index(['user_id', 'starts_on', 'ends_before'], 'academic_attendance_duty_user');
        });
        Schema::create('academic_daily_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $table->date('attendance_date');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['section_id', 'attendance_date'], 'academic_daily_section_date');
        });
        Schema::table('attendances', function (Blueprint $table) {
            $table->foreignId('academic_daily_register_id')->nullable()->constrained('academic_daily_registers')->restrictOnDelete();
            $table->foreignId('academic_placement_id')->nullable()->constrained('academic_placements')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('academic_daily_register_id');
            $table->dropConstrainedForeignId('academic_placement_id');
            $table->dropConstrainedForeignId('recorded_by');
        });
        Schema::dropIfExists('academic_daily_registers');
        Schema::dropIfExists('academic_attendance_duties');
        Schema::dropIfExists('academic_lesson_sessions');
        Schema::dropIfExists('academic_timetable_slots');
    }
};
