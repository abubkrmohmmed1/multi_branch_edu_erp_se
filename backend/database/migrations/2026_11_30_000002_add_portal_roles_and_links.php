<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('branch_admin')->change();
            $table->foreignId('guardian_id')->nullable()->after('branch_id')->constrained('guardians')->nullOnDelete();
            $table->foreignId('student_id')->nullable()->after('guardian_id')->constrained('students')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_id');
            $table->dropConstrainedForeignId('guardian_id');
        });
    }
};
