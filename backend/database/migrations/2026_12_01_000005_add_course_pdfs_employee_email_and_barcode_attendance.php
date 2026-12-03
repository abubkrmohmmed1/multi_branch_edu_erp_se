<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('email', 150)->nullable()->index()->after('full_name');
            $table->string('role_code', 48)->nullable()->after('job_title');
        });

        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->enum('method', ['manual', 'barcode'])->default('manual')->after('status');
        });

        Schema::create('course_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('file_name', 255);
            $table->string('file_path', 255);
            $table->unsignedBigInteger('file_size');
            $table->string('file_hash', 64);
            $table->longText('extracted_text')->nullable();
            $table->unsignedBigInteger('uploaded_by_user_id');
            $table->timestamps();

            $table->index(['course_id', 'file_hash'], 'course_mat_hash_idx');
        });

        Schema::table('ai_generations', function (Blueprint $table) {
            $table->unsignedBigInteger('material_id')->nullable()->after('lesson_id');
        });
    }

    public function down(): void
    {
        Schema::table('ai_generations', function (Blueprint $table) {
            $table->dropColumn('material_id');
        });
        Schema::dropIfExists('course_materials');
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->dropColumn('method');
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['email', 'role_code']);
        });
    }
};
