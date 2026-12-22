<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_stages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
        });
        if (DB::getDriverName() === 'sqlite') {
            // Use a native additive column: rebuilding grade_levels can affect its section foreign keys.
            DB::statement('ALTER TABLE grade_levels ADD COLUMN academic_stage_id INTEGER REFERENCES academic_stages(id) ON DELETE SET NULL');
        } else {
            Schema::table('grade_levels', function (Blueprint $table) {
                $table->foreignId('academic_stage_id')->nullable()->constrained('academic_stages')->nullOnDelete();
            });
        }

        foreach (['رياض الأطفال', 'الابتدائية', 'المتوسطة', 'الثانوية'] as $name) {
            DB::table('academic_stages')->insertOrIgnore(['name' => $name]);
        }
        DB::table('grade_levels')->select(['id', 'stage'])->chunkById(500, function ($grades) {
            foreach ($grades->groupBy('stage') as $label => $rows) {
                $name = (string) $label;
                // Keep ambiguous labels as legacy text until an admin classifies those grades.
                if (in_array(trim($name), ['', 'عام', 'معتمد'], true)) {
                    continue;
                }
                $key = ['name' => $name];
                DB::table('academic_stages')->insertOrIgnore($key);
                DB::table('grade_levels')->whereIn('id', $rows->pluck('id'))->update([
                    'academic_stage_id' => DB::table('academic_stages')->where($key)->value('id'),
                ]);
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE grade_levels DROP COLUMN academic_stage_id');
        } else {
            Schema::table('grade_levels', function (Blueprint $table) {
                $table->dropConstrainedForeignId('academic_stage_id');
            });
        }
        Schema::dropIfExists('academic_stages');
    }
};
