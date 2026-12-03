<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('institution_settings') && Schema::hasColumn('institution_settings', 'logo_url')) {
            Schema::table('institution_settings', function (Blueprint $table) {
                $table->longText('logo_url')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('institution_settings') && Schema::hasColumn('institution_settings', 'logo_url')) {
            Schema::table('institution_settings', function (Blueprint $table) {
                $table->text('logo_url')->nullable()->change();
            });
        }
    }
};
