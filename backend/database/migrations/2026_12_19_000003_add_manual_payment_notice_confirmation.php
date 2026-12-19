<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_notices', function (Blueprint $table) {
            $table->unsignedBigInteger('manual_payment_id')->nullable()->unique();
            $table->string('manual_evidence_source', 24)->nullable();
            $table->string('manual_account_ref', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_notices', function (Blueprint $table) {
            $table->dropUnique(['manual_payment_id']);
            $table->dropColumn(['manual_payment_id', 'manual_evidence_source', 'manual_account_ref']);
        });
    }
};
