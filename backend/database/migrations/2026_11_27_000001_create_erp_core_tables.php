<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 20)->unique();
            $table->string('city');
            $table->string('country')->default('Sudan');
            $table->string('currency_code', 3)->default('SDG');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->string('national_id', 32)->unique();
            $table->string('full_name');
            $table->string('phone', 30)->nullable();
            $table->enum('relationship_type', ['father', 'mother', 'guardian'])->default('father');
            $table->timestamps();
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('guardian_id')->nullable()->constrained('guardians')->nullOnDelete();
            $table->string('academic_code', 32)->unique();
            $table->string('full_name');
            $table->string('father_name_extracted')->nullable();
            $table->string('grade_level');
            $table->enum('sibling_match_status', ['exact_match', 'needs_review', 'new_guardian'])->default('new_guardian');
            $table->decimal('sibling_discount_percent', 5, 2)->default(0);
            $table->enum('status', ['active', 'transferred', 'graduated'])->default('active');
            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });

        Schema::create('fee_structures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('grade_level');
            $table->string('academic_year', 16);
            $table->decimal('tuition_amount', 12, 2);
            $table->decimal('transport_fee', 12, 2)->default(0);
            $table->decimal('sibling_discount_percent', 5, 2)->default(15.00);
            $table->string('currency_code', 3)->default('SDG');
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id');
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('fee_structures');
        Schema::dropIfExists('students');
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('branches');
    }
};
