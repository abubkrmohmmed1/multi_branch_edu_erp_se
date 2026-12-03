<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('stage', 60)->default('عام');
            $table->unsignedSmallInteger('sort_order')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
        });

        // Backfill any existing grade levels already referenced in fee_structures/courses/students
        $branches = DB::table('branches')->pluck('id');
        foreach ($branches as $branchId) {
            $existing = collect()
                ->merge(DB::table('fee_structures')->where('branch_id', $branchId)->pluck('grade_level'))
                ->merge(DB::table('courses')->where('branch_id', $branchId)->pluck('grade_level'))
                ->merge(DB::table('students')->where('branch_id', $branchId)->pluck('grade_level'))
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->unique()
                ->values();

            foreach ($existing as $idx => $gradeName) {
                DB::table('grade_levels')->insertOrIgnore([
                    'branch_id' => $branchId,
                    'name' => trim($gradeName),
                    'stage' => 'معتمد',
                    'sort_order' => $idx + 1,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_levels');
    }
};
