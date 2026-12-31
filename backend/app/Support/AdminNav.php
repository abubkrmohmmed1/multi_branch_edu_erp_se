<?php

namespace App\Support;

/**
 * أقسام لوحة الإدارة الظاهرة حسب صلاحيات الدور الشغّال.
 * مصدر واحد يستخدمه متحكم الويب وقالب اللوحة نفسه، حتى ما تختلف القائمة بين شاشة وشاشة.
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
}
