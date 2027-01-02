<?php

namespace App\Support;

use App\Services\Academics\AcademicSchedule;
use App\Services\Academics\ExamRounds;
use App\Services\Academics\LearningClassroom;
use App\Services\Academics\SupervisorScope;
use App\Services\Academics\TeacherCover;
use App\Services\PermissionCatalog;
use App\Services\StaffRoles;
use Illuminate\Http\Request;

/**
 * أقسام لوحة الإدارة الظاهرة حسب الدور الشغّال.
 * مصدر واحد يستخدمه متحكم الويب وقالب اللوحة نفسه، حتى تبقى القائمة نفسها في كل شاشة.
 */
final class AdminNav
{
    public static function visibility(array $permissions, array $addons): array
    {
        $has = fn (string ...$keys) => count(array_intersect($keys, $permissions)) > 0;

        return [
            'overview' => true,
            'branches' => $has('branches.view', 'branches.manage', 'students.view', 'students.admit', 'students.transfer'),
            'admissions' => $has('students.admit'),
            'finance' => $has('invoices.view', 'invoices.manage', 'payments.reconcile', 'fees.manage', 'fiscal.close'),
            'hr' => ! empty($addons['hr_payroll']) && $has('hr.manage', 'hr.attendance', 'payroll.manage'),
            'courses' => (! empty($addons['courses']) && $has('courses.manage')) || (! empty($addons['ai_assistant']) && $has('ai.use')),
            'reports' => $has('reports.view', 'reports.ai_advisor'),
            'audit_logs' => $has('reports.view', 'setup.manage'),
            'institution' => $has('setup.manage'),
        ];
    }

    /**
     * القائمة كاملة: الأقسام الأساسية زائد الأقسام اللي بتحكم عليها خدمات الأكاديميات.
     * نفس النتيجة لازم تطلع من متحكم الويب ومن القالب.
     */
    public static function forUser(Request $request, object $user, array $permissions, array $addons, ?int $selectedBranchId): array
    {
        $isGlobal = in_array($user->role, ['super_admin', 'finance_manager'], true) && $user->branch_id === null;
        $branchForRoles = $selectedBranchId ?? ($user->branch_id !== null ? (int) $user->branch_id : null);

        return self::visibility($permissions, $addons) + [
            'staff_roles' => $isGlobal || app(StaffRoles::class)->canAssign($user, $branchForRoles, 'exam_office'),
            'academic_enrollment' => count(array_filter(self::academicAccess($user))) > 0,
            'academic_schedule' => app(AcademicSchedule::class)->canAdmin($user),
            'academic_results' => app(ExamRounds::class)->canManage($user),
            'supervisor_sections' => app(SupervisorScope::class)->canAssign($user),
            'academic_learning' => app(LearningClassroom::class)->canLog($user),
            'academic_cover' => app(TeacherCover::class)->canAdmin($user),
            'attendance_duty' => $user->role === 'academic_supervisor' && in_array('attendance.manage', $permissions, true),
        ];
    }

    /** نفس بوابة شاشة القيد والفصول، على الدور الأساسي زي ما كانت. */
    private static function academicAccess(object $user): array
    {
        $permissions = PermissionCatalog::permissionsForRole($user->role);
        $global = $user->role === 'super_admin' && $user->branch_id === null && in_array('setup.manage', $permissions, true);
        $settings = $global || $user->branch_id !== null && in_array('setup.manage', $permissions, true);
        $teach = $settings || $user->branch_id !== null && $user->role === 'academic_supervisor' && in_array('courses.manage', $permissions, true);
        $enroll = $settings || $user->branch_id !== null && in_array('students.admit', $permissions, true);

        return ['global' => $global, 'settings' => $settings, 'teach' => $teach, 'enroll' => $enroll];
    }
}
