<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('institution_settings') && !Schema::hasColumn('institution_settings', 'ai_enforce_monthly_quota')) {
            Schema::table('institution_settings', function (Blueprint $table) {
                $table->boolean('ai_enforce_monthly_quota')->default(true)->after('ai_monthly_visual_limit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('institution_settings') && Schema::hasColumn('institution_settings', 'ai_enforce_monthly_quota')) {
            Schema::table('institution_settings', function (Blueprint $table) {
                $table->dropColumn('ai_enforce_monthly_quota');
            });
        }
    }
};
