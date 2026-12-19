<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statements', function (Blueprint $table) {
            $table->timestamp('excluded_at')->nullable();
            $table->unsignedBigInteger('excluded_by')->nullable();
            $table->string('exclusion_reason')->nullable();
        });
        Schema::table('pending_bank_payments', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->dropUnique(['branch_id', 'reference_no']);
            $table->index(['branch_id', 'reference_no']);
        });
    }

    public function down(): void
    {
        if (DB::table('bank_statements')->whereNotNull('excluded_at')->exists()
            || DB::table('pending_bank_payments')->whereNotNull('cancelled_at')->exists()) {
            throw new RuntimeException('Cannot drop completed review decisions. Restore a verified backup or roll forward.');
        }
        Schema::table('pending_bank_payments', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'reference_no']);
            $table->unique(['branch_id', 'reference_no']);
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancellation_reason']);
        });
        Schema::table('bank_statements', fn (Blueprint $table) => $table->dropColumn([
            'excluded_at', 'excluded_by', 'exclusion_reason',
        ]));
    }
};
