<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_moves', fn (Blueprint $table) => $table->index(['branch_id', 'currency_code', 'state', 'date', 'id'], 'moves_financial_report_scope'));
    }

    public function down(): void
    {
        Schema::table('account_moves', fn (Blueprint $table) => $table->dropIndex('moves_financial_report_scope'));
    }
};
