<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->unique()->constrained('employees')->nullOnDelete();
            $table->dateTime('staff_invitation_expires_at')->nullable();
            $table->unsignedInteger('auth_version')->default(1);
        });
        Schema::table('api_tokens', fn (Blueprint $table) => $table->unsignedInteger('auth_version')->default(1));

        // Do not allow old, possibly shared temporary passwords to activate staff accounts.
        DB::table('users')->where('must_change_password', true)->whereNotIn('role', ['student', 'guardian'])
            ->update(['staff_invitation_expires_at' => now()->subDay()]);
        // Existing teacher accounts are deliberately not matched by name or email.
    }

    public function down(): void
    {
        Schema::table('api_tokens', fn (Blueprint $table) => $table->dropColumn('auth_version'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropUnique(['employee_id']);
            $table->dropColumn(['employee_id', 'staff_invitation_expires_at', 'auth_version']);
        });
    }
};
