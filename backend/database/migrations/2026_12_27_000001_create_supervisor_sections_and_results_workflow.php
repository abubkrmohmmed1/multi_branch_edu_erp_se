<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'exams.results_publish';

    public function up(): void
    {
        Schema::create('academic_supervisor_sections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('section_id')->constrained('academic_sections')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->unique(['section_id', 'user_id']);
        });
        // A branch with no row here keeps the previous results permissions.
        Schema::create('academic_results_workflows', function (Blueprint $t) {
            $t->foreignId('branch_id')->primary()->constrained()->cascadeOnDelete();
            $t->foreignId('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('enabled_at')->nullable();
        });
        // Seeding only inserts missing roles, so existing role rows need the new permission added here.
        $this->permission(true);
    }

    public function down(): void
    {
        $this->permission(false);
        Schema::dropIfExists('academic_results_workflows');
        Schema::dropIfExists('academic_supervisor_sections');
    }

    private function permission(bool $grant): void
    {
        foreach (DB::table('erp_roles')->where('code', 'exam_office')->get(['id', 'permissions']) as $role) {
            $list = array_values(array_diff(json_decode($role->permissions, true) ?? [], [self::PERMISSION]));
            if ($grant) {
                $list[] = self::PERMISSION;
            }
            DB::table('erp_roles')->where('id', $role->id)->update(['permissions' => json_encode($list)]);
        }
        Cache::forget('erp_roles_map');
    }
};
