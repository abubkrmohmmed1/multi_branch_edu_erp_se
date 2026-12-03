<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_settings', function (Blueprint $table) {
            $table->unsignedInteger('ai_monthly_request_limit')->default(100)->after('addon_features');
            $table->unsignedBigInteger('ai_monthly_token_limit')->default(250000)->after('ai_monthly_request_limit');
            $table->unsignedInteger('ai_max_input_chars')->default(12000)->after('ai_monthly_token_limit');
        });

        Schema::table('lessons', function (Blueprint $table) {
            $table->text('ai_summary')->nullable()->after('content_summary');
            $table->boolean('ai_summary_approved')->default(false)->after('ai_summary');
        });

        Schema::create('ai_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('courses')->cascadeOnDelete();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->enum('action_type', ['divide_lessons', 'lesson_summary', 'flashcards', 'exam_questions']);
            $table->string('input_hash', 64);
            $table->string('input_preview', 240)->nullable();
            $table->enum('status', ['pending', 'processing', 'draft', 'approved', 'rejected', 'failed'])->default('pending');
            $table->json('result_payload')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->string('model_name', 64)->default('gemini-2.5-flash');
            $table->string('error_message')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['course_id', 'action_type', 'input_hash', 'status'], 'ai_gen_cache_idx');
            $table->index(['branch_id', 'status']);
        });

        Schema::create('ai_monthly_usages', function (Blueprint $table) {
            $table->id();
            $table->string('usage_month', 7)->unique();
            $table->unsignedInteger('requests_used')->default(0);
            $table->unsignedBigInteger('tokens_used')->default(0);
            $table->timestamps();
        });

        Schema::create('flashcards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->unsignedBigInteger('ai_generation_id')->nullable();
            $table->text('front_text');
            $table->text('back_text');
            $table->boolean('is_approved')->default(false);
            $table->timestamps();

            $table->index(['course_id', 'is_approved'], 'flashcards_course_approved_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flashcards');
        Schema::dropIfExists('ai_monthly_usages');
        Schema::dropIfExists('ai_generations');
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn(['ai_summary', 'ai_summary_approved']);
        });
        Schema::table('institution_settings', function (Blueprint $table) {
            $table->dropColumn(['ai_monthly_request_limit', 'ai_monthly_token_limit', 'ai_max_input_chars']);
        });
    }
};
