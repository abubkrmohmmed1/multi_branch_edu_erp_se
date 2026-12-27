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
        'fiscal_closing' => 'إغلاق السنة المالية وترحيل الأرصدة',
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
        'guardian_portal' => true,
        'student_portal' => true,
        'ai_assistant' => false,
        'ai_visual_studio' => true,
    ];

    public const PLAN_PRESETS = [
        'starter' => [
            'label_ar' => 'الباقة الأساسية',
            'max_branches' => null,
            'max_students' => null,
            'features' => [
                'courses' => false,
                'behavior' => false,
                'question_bank' => false,
                'transport' => false,
                'inventory' => false,
                'hr_payroll' => false,
                'guardian_portal' => true,
                'student_portal' => false,
                'ai_assistant' => false,
                'ai_visual_studio' => false,
            ],
        ],
        'academic' => [
            'label_ar' => 'الباقة الأكاديمية',
            'max_branches' => null,
            'max_students' => null,
            'features' => [
                'courses' => true,
                'behavior' => true,
                'question_bank' => true,
                'transport' => true,
                'inventory' => false,
                'hr_payroll' => true,
                'guardian_portal' => true,
                'student_portal' => true,
                'ai_assistant' => false,
                'ai_visual_studio' => false,
            ],
        ],
        'enterprise' => [
            'label_ar' => 'الباقة الشاملة + AI',
            'max_branches' => null,
            'max_students' => null,
            'features' => [
                'courses' => true,
                'behavior' => true,
                'question_bank' => true,
                'transport' => true,
                'inventory' => true,
                'hr_payroll' => true,
                'guardian_portal' => true,
                'student_portal' => true,
                'ai_assistant' => true,
                'ai_visual_studio' => true,
            ],
        ],
        'demo' => [
            'label_ar' => 'نسخة الديمو التجريبية',
            'max_branches' => 2,
            'max_students' => 30,
            'features' => [
                'courses' => true,
                'behavior' => true,
                'question_bank' => true,
                'transport' => true,
                'inventory' => true,
                'hr_payroll' => true,
                'guardian_portal' => true,
                'student_portal' => true,
                'ai_assistant' => true,
                'ai_visual_studio' => true,
            ],
        ],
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
        'exams.results_publish',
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
                'permissions' => ['branches.view', 'students.view', 'exams.print', 'exams.results_publish', 'reports.view'],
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

    /** صلاحيات الحساب = دوره الأساسي + كل الأدوار المسندة له. */
    public static function permissionsForUser(object $user): array
    {
        return app(StaffRoles::class)->permissionsForUser($user);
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

    public static function licenseSummary(): array
    {
        self::ensureDefaultsSeeded();
        $row = Cache::remember('erp_license_summary', 300, function () {
            return DB::table('institution_settings')->first();
        });

        $planName = (string) ($row->plan_name ?? 'custom');
        $planLabelAr = self::PLAN_PRESETS[$planName]['label_ar'] ?? 'تخصيص يدوي';
        $maxBranches = isset($row->max_branches) && (int) $row->max_branches > 0 ? (int) $row->max_branches : null;
        $maxStudents = isset($row->max_students) && (int) $row->max_students > 0 ? (int) $row->max_students : null;
        $expiresAt = !empty($row->license_expires_at) ? (string) $row->license_expires_at : null;
        $isExpired = $expiresAt !== null && $expiresAt < now()->toDateString();

        return [
            'plan_name' => $planName,
            'plan_label_ar' => $planLabelAr,
            'max_branches' => $maxBranches,
            'max_students' => $maxStudents,
            'license_expires_at' => $expiresAt,
            'is_expired' => $isExpired,
            'current_branches' => DB::table('branches')->count(),
            'current_students' => DB::table('students')->count(),
        ];
    }

    public static function checkBranchQuotaError(): ?string
    {
        $license = self::licenseSummary();
        if ($license['is_expired']) {
            return 'انتهت صلاحية ترخيص المؤسسة بتاريخ ' . $license['license_expires_at'] . '. يرجى التواصل مع مزود الخدمة لتجديد الترخيص.';
        }
        if ($license['max_branches'] !== null && $license['current_branches'] >= $license['max_branches']) {
            return "تم الوصول إلى الحد الأقصى لعدد الأفرع المرخّصة ({$license['max_branches']}). يرجى الترقية عبر مزود الخدمة.";
        }
        return null;
    }

    public static function checkStudentQuotaError(): ?string
    {
        $license = self::licenseSummary();
        if ($license['is_expired']) {
            return 'انتهت صلاحية ترخيص المؤسسة بتاريخ ' . $license['license_expires_at'] . '. يرجى التواصل مع مزود الخدمة لتجديد الترخيص.';
        }
        if ($license['max_students'] !== null && $license['current_students'] >= $license['max_students']) {
            return "تم الوصول إلى الحد الأقصى لعدد الطلاب المرخّصين ({$license['max_students']}). يرجى الترقية عبر مزود الخدمة.";
        }
        return null;
    }

    public static function clearCache(): void
    {
        Cache::forget('erp_roles_map');
        Cache::forget('erp_addon_features');
        Cache::forget('erp_license_summary');
    }
}
