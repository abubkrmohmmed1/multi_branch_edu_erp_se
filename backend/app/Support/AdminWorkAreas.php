<?php

namespace App\Support;

final class AdminWorkAreas
{
    public static function visible(string $role, array $visibility): array
    {
        $areas = [
            'students' => ['القبول والطلاب', 'الأفرع والتسجيل وملفات الطلاب', [
                'admissions' => ['/admin/admissions', 'التسجيل وأولياء الأمور', 'سجّل الطلاب الجدد وراجع بيانات الأسرة.'],
                'branches' => ['/admin/branches', 'الأفرع والطلاب', 'اعرض سجل الطلاب حسب صلاحيتك ونطاق العمل.'],
            ]],
            'academics' => ['الشؤون الأكاديمية', 'الجدول والحضور والإعداد والتدريس', [
                'academic_schedule' => ['/admin/academic-schedule', 'الجدول والحضور', 'راجع الجدول والحضور حسب صلاحيتك.'],
                'academic_learning' => ['/admin/academic-learning/log', 'سجل نشر الدروس والواجبات', 'تابع المنشورات من غير تعديل أو اعتماد.'],
                'academic_enrollment' => ['/admin/academic-enrollment?step=stages', 'القيد والفصول', 'الإعداد الأكاديمي والإسناد والقيد حسب صلاحيتك.'],
                'academic_cover' => ['/admin/academic-cover', 'تغطية وتبديل الحصص', 'راجع طلبات التغطية والتبديل.'],
                'attendance_duty' => ['/admin/attendance-duty', 'فصول التحضير المكلّف بيها', 'افتح الفصول المسندة ليك للتحضير.'],
                'supervisor_sections' => ['/admin/supervisor-sections', 'فصول المشرفين', 'حدد الفصول المسندة لكل مشرف.'],
                'academic_results' => ['/admin/academic-results', 'دورات الامتحانات والنتائج', 'افتح الدورات والنتائج حسب صلاحيتك.'],
                'courses' => ['/admin/courses', 'المقررات والمحتوى', 'افتح أدوات المقررات والمحتوى المتاحة ليك.'],
            ]],
            'operations' => ['المالية والموارد البشرية', 'الفواتير وبنكك وشؤون الموظفين', [
                'finance' => ['/admin/finance', 'المالية وبنكك', 'راجع الفواتير والإيصالات والمطابقة حسب صلاحيتك.'],
                'hr' => ['/admin/hr', 'الموارد البشرية', 'افتح سجل الموظفين والحضور والرواتب حسب صلاحيتك.'],
            ]],
            'oversight' => ['التقارير وإدارة النظام', 'التقارير وإعدادات المؤسسة والتدقيق', [
                'reports' => ['/admin/reports', 'التقارير', 'اعرض التقارير المتاحة لحسابك.'],
                'institution' => ['/admin/institution', 'المؤسسة والأدوار', 'افتح إعدادات المؤسسة والأدوار والصلاحيات.'],
                'staff_roles' => ['/admin/staff-roles', 'الأدوار الإلزامية والإسناد', 'راجع تغطية الأدوار في الفرع واسند كل دور لشخص مسمّى.'],
                'audit_logs' => ['/admin/audit-logs', 'سجل التدقيق', 'راجع التغييرات حسب نطاق عملك.'],
            ]],
        ];

        // المعلم ما بيدخلش أقسام الإدارة؛ قائمته هي مساحته وأدواته فقط.
        if ($role === 'teacher') {
            return ['teacher' => [
                'label' => 'مساحة المعلم',
                'description' => 'فصولك وجدولك وأدواتك',
                'links' => [
                    'teacher_home' => ['/admin', 'مساحة المعلم', 'الفصول المسندة ليك وأدواتها.'],
                    'attendance_duty' => ['/admin/attendance-duty', 'فصول التحضير المكلّف بيها', 'افتح الفصول المسندة ليك للتحضير.'],
                ],
            ]];
        }

        $first = match ($role) {
            'academic_supervisor', 'vice_principal', 'super_admin' => 'academics',
            'finance_manager', 'accountant', 'hr_officer' => 'operations',
            'exam_office' => 'oversight',
            default => 'students',
        };
        $order = [$first => $areas[$first]] + $areas;
        $visible = [];
        foreach ($order as $id => [$label, $description, $links]) {
            if ($role === 'hr_officer' && $id === 'operations') {
                $links = ['hr' => $links['hr']] + $links;
            }
            $links = array_filter($links, fn (string $key) => ! empty($visibility[$key]), ARRAY_FILTER_USE_KEY);
            if ($links !== []) {
                $visible[$id] = ['label' => $label, 'description' => $description, 'links' => $links];
            }
        }

        return $visible;
    }
}
