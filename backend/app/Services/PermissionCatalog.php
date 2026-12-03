<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PermissionCatalog
{
    public const CORE_FEATURES = [
        'branches' => 'إدارة الأفرع وعزل البيانات',
        'admissions' => 'القبول والتسجيل والنقل',
        'fees' => 'هياكل الرسوم والخصومات',
        'invoices' => 'الفواتير والأقساط والمطابقة البنكية',
        'attendance' => 'الحضور والغياب اليومي',
        'timetables' => 'الجداول الدراسية ومنع التعارض',
        'exams' => 'الامتحانات والدرجات والشهادات',
    ];

    public const DEFAULT_ADDON_FEATURES = [
        'courses' => true,
        'behavior' => true,
        'question_bank' => true,
        'transport' => true,
        'inventory' => true,
        'hr_payroll' => true,
        'fiscal_closing' => true,
        'guardian_portal' => true,
        'student_portal' => true,
        'ai_assistant' => false,
        'ai_visual_studio' => true,
    ];

    public const QUESTION_TEMPLATES = [
        'mcq' => [
            'label_ar' => 'اختيار من متعدد',
            'label_en' => 'Multiple Choice',
            'requires_options' => true,
            'default_marks' => 2,
        ],
        'true_false' => [
            'label_ar' => 'صح أم خطأ',
            'label_en' => 'True / False',
            'requires_options' => false,
            'default_marks' => 1,
        ],
        'short_answer' => [
            'label_ar' => 'أكمل / إجابة قصيرة',
            'label_en' => 'Short Answer / Fill in the Blank',
            'requires_options' => false,
            'default_marks' => 2,
        ],
        'essay' => [
            'label_ar' => 'سؤال مقالي / تعليل / مسألة',
            'label_en' => 'Essay / Problem Solving',
            'requires_options' => false,
            'default_marks' => 5,
        ],
        'matching' => [
            'label_ar' => 'صل العمود (أ) بالعمود (ب)',
            'label_en' => 'Matching Columns',
            'requires_options' => true,
            'default_marks' => 4,
        ],
    ];

    public const ALL_PERMISSIONS = [
        'setup.manage',
        'branches.view',
        'branches.manage',
        'students.view',
        'students.admit',
        'students.transfer',
        'fees.manage',
        'invoices.view',
        'invoices.manage',
        'payments.reconcile',
        'notices.submit',
        'fiscal.close',
        'attendance.manage',
        'timetable.manage',
        'exams.manage',
        'exams.print',
        'courses.manage',
        'behavior.manage',
        'questions.manage',
        'hr.manage',
        'hr.attendance',
        'payroll.manage',
        'inventory.manage',
        'transport.manage',
        'ai.use',
        'reports.view',
        'reports.ai_advisor',
        'portal.access',
    ];

    public static function defaultRoles(): array
    {
        return [
            [
                'code' => 'super_admin',
                'display_name_ar' => 'المدير العام (الإدارة العليا)',
                'display_name_en' => 'General Director',
                'scope' => 'global',
                'permissions' => self::ALL_PERMISSIONS,
            ],
            [
                'code' => 'branch_director',
                'display_name_ar' => 'مدير الفرع (إشرافي)',
                'display_name_en' => 'Branch Director',
                'scope' => 'branch',
                // Supervisory role: views branch reports, oversees HR/payroll/staff attendance/transfers
                'permissions' => [
                    'branches.view', 'students.view', 'students.transfer',
                    'invoices.view', 'hr.manage', 'hr.attendance', 'payroll.manage', 'exams.print', 'reports.view', 'reports.ai_advisor',
                ],
            ],
            [
                'code' => 'vice_principal',
                'display_name_ar' => 'الوكيل',
                'display_name_en' => 'Vice Principal',
                'scope' => 'branch',
                'permissions' => [
                    'branches.view', 'students.view', 'students.admit',
                    'attendance.manage', 'timetable.manage', 'behavior.manage', 'reports.view',
                ],
            ],
            [
                'code' => 'finance_manager',
                'display_name_ar' => 'المدير المالي',
                'display_name_en' => 'Finance Manager',
                'scope' => 'global',
                'permissions' => [
                    'branches.view', 'fees.manage', 'invoices.view', 'invoices.manage',
                    'payments.reconcile', 'notices.submit', 'fiscal.close', 'payroll.manage', 'reports.view', 'reports.ai_advisor',
                ],
            ],
            [
                'code' => 'accountant',
                'display_name_ar' => 'المحاسب',
                'display_name_en' => 'Accountant',
                'scope' => 'branch',
                'permissions' => [
                    'branches.view', 'students.view', 'fees.manage', 'invoices.view',
                    'invoices.manage', 'payments.reconcile', 'notices.submit', 'reports.view',
                ],
            ],
            [
                'code' => 'academic_supervisor',
                'display_name_ar' => 'المشرف الأكاديمي',
                'display_name_en' => 'Academic Supervisor',
                'scope' => 'branch',
                'permissions' => [
                    'branches.view', 'students.view', 'timetable.manage', 'exams.manage',
                    'exams.print', 'courses.manage', 'questions.manage', 'attendance.manage', 'ai.use', 'reports.view', 'reports.ai_advisor',
                ],
            ],
            [
                'code' => 'hr_officer',
                'display_name_ar' => 'مسؤول التوظيف والموارد البشرية',
                'display_name_en' => 'HR Officer',
                'scope' => 'branch',
                'permissions' => ['branches.view', 'hr.manage', 'hr.attendance', 'payroll.manage', 'reports.view', 'reports.ai_advisor'],
            ],
            [
                'code' => 'admissions',
                'display_name_ar' => 'موظف القبول والتسجيل',
                'display_name_en' => 'Admissions Officer',
                'scope' => 'branch',
                'permissions' => [
                    'branches.view', 'students.view', 'students.admit', 'students.transfer',
                    'notices.submit', 'transport.manage',
                ],
            ],
            [
                'code' => 'teacher',
                'display_name_ar' => 'المعلم',
                'display_name_en' => 'Teacher',
                'scope' => 'branch',
                'permissions' => [
                    'branches.view', 'students.view', 'attendance.manage', 'timetable.manage',
                    'exams.manage', 'exams.print', 'courses.manage', 'behavior.manage', 'questions.manage', 'ai.use',
                ],
            ],
            [
                'code' => 'exam_office',
                'display_name_ar' => 'مكتب الامتحانات',
                'display_name_en' => 'Exam Office',
                'scope' => 'branch',
                'permissions' => ['branches.view', 'exams.print', 'reports.view'],
            ],
            [
                'code' => 'storekeeper',
                'display_name_ar' => 'أمين المستودع والعهد',
                'display_name_en' => 'Storekeeper',
                'scope' => 'branch',
                'permissions' => ['branches.view', 'inventory.manage'],
            ],
            [
                'code' => 'guardian',
                'display_name_ar' => 'ولي الأمر',
                'display_name_en' => 'Guardian',
                'scope' => 'portal',
                'permissions' => ['portal.access', 'notices.submit'],
            ],
            [
                'code' => 'student',
                'display_name_ar' => 'الطالب',
                'display_name_en' => 'Student',
                'scope' => 'portal',
                'permissions' => ['portal.access'],
            ],
        ];
    }

    public static function ensureDefaultsSeeded(): void
    {
        if (DB::table('institution_settings')->count() === 0) {
            DB::table('institution_settings')->insert([
                'institution_name' => 'المؤسسة التعليمية',
                'setup_completed' => false,
                'core_features' => json_encode(array_keys(self::CORE_FEATURES)),
                'addon_features' => json_encode(self::DEFAULT_ADDON_FEATURES),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $existingCodes = DB::table('erp_roles')->pluck('code')->all();
        foreach (self::defaultRoles() as $role) {
            if (!in_array($role['code'], $existingCodes, true)) {
                DB::table('erp_roles')->insert([
                    'code' => $role['code'],
                    'display_name_ar' => $role['display_name_ar'],
                    'display_name_en' => $role['display_name_en'],
                    'scope' => $role['scope'],
                    'permissions' => json_encode($role['permissions']),
                    'is_system' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public static function enabledAddonFeatures(): array
    {
        return array_filter(self::addonFeatures(), fn ($enabled) => $enabled === true);
    }

    public static function permissionsForRole(string $roleCode): array
    {
        self::ensureDefaultsSeeded();
        $rolesMap = Cache::remember('erp_roles_map', 300, function () {
            return DB::table('erp_roles')->get()->mapWithKeys(function ($r) {
                return [$r->code => json_decode($r->permissions, true) ?? []];
            })->all();
        });

        return $rolesMap[$roleCode] ?? [];
    }

    public static function addonFeatures(): array
    {
        self::ensureDefaultsSeeded();
        return Cache::remember('erp_addon_features', 300, function () {
            $row = DB::table('institution_settings')->first();
            $stored = $row ? (json_decode($row->addon_features, true) ?? []) : [];
            return array_merge(self::DEFAULT_ADDON_FEATURES, $stored);
        });
    }

    public static function clearCache(): void
    {
        Cache::forget('erp_roles_map');
        Cache::forget('erp_addon_features');
    }
}
