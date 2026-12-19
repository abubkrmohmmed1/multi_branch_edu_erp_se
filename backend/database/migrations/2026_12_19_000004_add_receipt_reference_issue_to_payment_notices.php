<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_notices', fn (Blueprint $table) => $table->boolean('receipt_reference_missing')->default(false));
    }

    public function down(): void
    {
        Schema::table('payment_notices', fn (Blueprint $table) => $table->dropColumn('receipt_reference_missing'));
    }
};
