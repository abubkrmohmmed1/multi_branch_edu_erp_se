<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_settings', function (Blueprint $table) {
            $table->json('ai_routing_config')->nullable()->after('ai_max_input_chars');
            $table->unsignedInteger('ai_student_monthly_request_limit')->default(200)->after('ai_routing_config');
            $table->unsignedBigInteger('ai_student_monthly_token_limit')->default(250000)->after('ai_student_monthly_request_limit');
            $table->unsignedInteger('ai_monthly_visual_limit')->default(100)->after('ai_student_monthly_token_limit');
        });

        Schema::table('ai_monthly_usages', function (Blueprint $table) {
            $table->string('pool', 20)->default('staff')->after('usage_month');
            $table->unsignedInteger('visuals_used')->default(0)->after('tokens_used');
            $table->dropUnique(['usage_month']);
            $table->unique(['usage_month', 'pool'], 'ai_monthly_usages_month_pool_unique');
        });

        Schema::table('ai_generations', function (Blueprint $table) {
            $table->string('action_type', 40)->change();
            $table->unsignedInteger('page_from')->nullable()->after('material_id');
            $table->unsignedInteger('page_to')->nullable()->after('page_from');
        });

        Schema::create('lesson_visual_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->unsignedBigInteger('ai_generation_id')->nullable();
            $table->string('kind', 30);
            $table->string('title', 180);
            $table->text('caption_ar')->nullable();
            $table->text('prompt_en')->nullable();
            $table->longText('payload_json')->nullable();
            $table->string('file_path', 255)->nullable();
            $table->string('status', 20)->default('approved');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['course_id', 'status'], 'lesson_visual_course_status_idx');
            $table->index(['lesson_id', 'status'], 'lesson_visual_lesson_status_idx');
        });

        Schema::create('ai_report_insight_caches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('role_code', 40);
            $table->string('period_key', 80);
            $table->string('kpi_hash', 64);
            $table->longText('payload_json');
            $table->string('model_name', 80)->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'role_code', 'period_key', 'kpi_hash'], 'ai_report_insight_unique');
        });

        Schema::table('payment_notices', function (Blueprint $table) {
            $table->string('receipt_image_path', 255)->nullable()->after('reference_no');
        });
    }

    public function down(): void
    {
        Schema::table('payment_notices', function (Blueprint $table) {
            $table->dropColumn('receipt_image_path');
        });

        Schema::dropIfExists('ai_report_insight_caches');
        Schema::dropIfExists('lesson_visual_assets');

        Schema::table('ai_generations', function (Blueprint $table) {
            $table->dropColumn(['page_from', 'page_to']);
        });

        Schema::table('ai_monthly_usages', function (Blueprint $table) {
            $table->dropUnique('ai_monthly_usages_month_pool_unique');
            $table->unique(['usage_month']);
            $table->dropColumn(['pool', 'visuals_used']);
        });

        Schema::table('institution_settings', function (Blueprint $table) {
            $table->dropColumn([
                'ai_routing_config',
                'ai_student_monthly_request_limit',
                'ai_student_monthly_token_limit',
                'ai_monthly_visual_limit',
            ]);
        });
    }
};
