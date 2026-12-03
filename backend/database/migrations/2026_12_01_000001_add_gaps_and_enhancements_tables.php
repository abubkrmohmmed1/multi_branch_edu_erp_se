<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gap Fix: Guardian Payment Notices Workflow for Accountant Reconciliation
        Schema::create('payment_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('guardian_id')->constrained('guardians')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('bank_name', 100)->default('بنك الخرطوم - بنكك');
            $table->string('reference_no', 64)->index();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });

        // Enhancement 1: Behavior & Conduct Notes + WhatsApp/SMS Alerts (etqan.app / EduPartner)
        Schema::create('behavior_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->enum('type', ['positive', 'warning', 'violation'])->default('positive');
            $table->string('title', 150);
            $table->text('notes')->nullable();
            $table->boolean('parent_notified')->default(true);
            $table->timestamps();

            $table->index(['branch_id', 'student_id']);
        });

        // Enhancement 2: Assignments linked to Courses (OpenEduCat)
        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->date('due_date');
            $table->decimal('max_score', 6, 2)->default(20.00);
            $table->timestamps();
        });

        // Enhancement 3: Transport / Bus Routes (OpenEduCat)
        Schema::create('transport_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('route_name', 120);
            $table->string('driver_name', 120);
            $table->string('driver_phone', 30);
            $table->string('vehicle_plate', 40);
            $table->decimal('monthly_fee', 10, 2)->default(0);
            $table->string('currency_code', 3)->default('SDG');
            $table->unsignedSmallInteger('capacity')->default(30);
            $table->timestamps();
        });

        Schema::table('students', function (Blueprint $table) {
            $table->foreignId('transport_route_id')->nullable()->after('grade_level')->constrained('transport_routes')->nullOnDelete();
        });

        // Enhancement 4: Question Bank (Al-shwaib)
        Schema::create('question_bank', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('grade_level', 80);
            $table->string('subject_name', 100);
            $table->text('question_text');
            $table->enum('question_type', ['mcq', 'essay', 'true_false'])->default('mcq');
            $table->enum('difficulty', ['easy', 'medium', 'hard'])->default('medium');
            $table->string('answer_key')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'grade_level', 'subject_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_bank');
        Schema::table('students', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transport_route_id');
        });
        Schema::dropIfExists('transport_routes');
        Schema::dropIfExists('assignments');
        Schema::dropIfExists('behavior_records');
        Schema::dropIfExists('payment_notices');
    }
};
