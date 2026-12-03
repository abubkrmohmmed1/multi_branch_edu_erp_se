<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('institution_settings', 'plan_name')) {
                $table->string('plan_name', 60)->default('custom')->after('addon_features');
            }
            if (!Schema::hasColumn('institution_settings', 'max_branches')) {
                $table->unsignedInteger('max_branches')->nullable()->after('plan_name');
            }
            if (!Schema::hasColumn('institution_settings', 'max_students')) {
                $table->unsignedInteger('max_students')->nullable()->after('max_branches');
            }
            if (!Schema::hasColumn('institution_settings', 'license_expires_at')) {
                $table->date('license_expires_at')->nullable()->after('max_students');
            }
        });
    }

    public function down(): void
    {
        Schema::table('institution_settings', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['plan_name', 'max_branches', 'max_students', 'license_expires_at'],
                fn (string $col) => Schema::hasColumn('institution_settings', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
