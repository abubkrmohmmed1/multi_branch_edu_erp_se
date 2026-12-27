<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EXAM_OFFICE_PERMISSION = 'students.view';

    public function up(): void
    {
        Schema::create('staff_role_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $t->string('role_code', 48);
            $t->string('scope_type', 12)->default('branch');
            $t->string('note', 190)->nullable();
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'branch_id', 'role_code', 'scope_type'], 'staff_role_assignment_unique');
            $t->index(['branch_id', 'role_code', 'revoked_at'], 'staff_role_branch_role');
        });

        Schema::create('staff_role_assignment_scopes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assignment_id')->constrained('staff_role_assignments')->cascadeOnDelete();
            $t->foreignId('stage_id')->nullable()->constrained('academic_stages')->nullOnDelete();
            $t->foreignId('grade_id')->nullable()->constrained('grade_levels')->nullOnDelete();
            $t->timestamps();
            $t->index(['assignment_id'], 'staff_role_scope_assignment');
        });

        $this->backfillExistingRoles();
        $this->examOfficeStudentLists();
    }

    public function down(): void
    {
        $this->examOfficeStudentLists(false);
        Schema::dropIfExists('staff_role_assignment_scopes');
        Schema::dropIfExists('staff_role_assignments');
    }

    /** كل حساب موظف حالي بياخد إسناد مسمّى بدوره الأساسي، عشان التغطية تبان من أول يوم. */
    private function backfillExistingRoles(): void
    {
        $roleScopes = DB::table('erp_roles')->pluck('scope', 'code');

        DB::table('users')
            ->select(['id', 'role', 'branch_id'])
            ->whereNotIn('role', ['student', 'guardian'])
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($roleScopes) {
                foreach ($users as $user) {
                    $code = (string) $user->role;
                    if ($code === '' || ($roleScopes[$code] ?? 'portal') === 'portal') {
                        continue;
                    }
                    DB::table('staff_role_assignments')->insertOrIgnore([
                        'user_id' => $user->id,
                        'branch_id' => $roleScopes[$code] === 'global' ? null : $user->branch_id,
                        'role_code' => $code,
                        'scope_type' => 'branch',
                        'note' => 'ترحيل تلقائي من الدور الأساسي عند تفعيل الإسناد المسمّى.',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    /** مكتب الامتحانات بيحتاج قوائم الطلاب عشان يبني كشوف النتائج. */
    private function examOfficeStudentLists(bool $grant = true): void
    {
        foreach (DB::table('erp_roles')->where('code', 'exam_office')->get(['id', 'permissions']) as $role) {
            $list = array_values(array_diff(json_decode($role->permissions, true) ?? [], [self::EXAM_OFFICE_PERMISSION]));
            if ($grant) {
                $list[] = self::EXAM_OFFICE_PERMISSION;
            }
            DB::table('erp_roles')->where('id', $role->id)->update(['permissions' => json_encode($list)]);
        }
        Cache::forget('erp_roles_map');
    }
};
