<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_bank', function (Blueprint $table) {
            $table->json('options')->nullable()->after('question_text');
        });

        Schema::create('ai_student_study_caches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained('lessons')->cascadeOnDelete();
            $table->enum('action_type', ['explain_simple', 'lesson_quiz', 'ask_question']);
            $table->string('question_hash', 64);
            $table->json('result_payload');
            $table->string('model_name', 64)->default('gemini-3.8-flash');
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();

            $table->unique(['lesson_id', 'action_type', 'question_hash'], 'ai_student_cache_unique');
        });

        Schema::create('ai_student_daily_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('usage_date');
            $table->unsignedSmallInteger('requests_used')->default(0);
            $table->timestamps();

            $table->unique(['student_id', 'usage_date'], 'ai_student_daily_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_student_daily_usages');
        Schema::dropIfExists('ai_student_study_caches');
        Schema::table('question_bank', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
