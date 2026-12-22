<?php

namespace App\Services\Academics;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicStages
{
    public function createStage(string $name): int
    {
        $key = ['name' => $name];
        if (! DB::table('academic_stages')->insertOrIgnore($key)) {
            throw ValidationException::withMessages(['stage_name' => 'المرحلة دي مسجلة بالفعل في المؤسسة.']);
        }

        return (int) DB::table('academic_stages')->where($key)->value('id');
    }

    public function existingStageId(string $name): ?int
    {
        $id = DB::table('academic_stages')->where('name', $name)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function stage(int $stage): object
    {
        return DB::table('academic_stages')->find($stage)
            ?? throw ValidationException::withMessages(['academic_stage_id' => 'اختار مرحلة من قائمة المؤسسة.']);
    }

    public function createGrade(int $branch, string $name, object $stage): int
    {
        $grades = DB::table('grade_levels')->where('branch_id', $branch);
        $sortOrder = (int) ((clone $grades)->max('sort_order') ?? 0) + 1;
        if (! DB::table('grade_levels')->insertOrIgnore(['branch_id' => $branch, 'name' => $name,
            'stage' => $stage->name, 'academic_stage_id' => $stage->id,
            'sort_order' => $sortOrder, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()])) {
            throw ValidationException::withMessages(['grade_name' => 'الصف ده مسجل بالفعل في الفرع.']);
        }

        return (int) $grades->where('name', $name)->value('id');
    }
}
