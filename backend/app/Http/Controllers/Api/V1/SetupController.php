<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SetupController extends Controller
{
    public function branding(): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();

        return response()->json([
            'institution_name' => $settings?->institution_name ?? 'مدار الأفرع',
            'logo_url' => $settings?->logo_url ?? null,
            'exam_header_subtitle' => $settings?->exam_header_subtitle ?? null,
            'setup_completed' => (bool) ($settings?->setup_completed ?? false),
        ]);
    }

    public function status(): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();
        $roles = DB::table('erp_roles')->orderBy('id')->get()->map(function ($r) {
            $r->permissions = json_decode($r->permissions, true) ?? [];
            return $r;
        });

        return response()->json([
            'institution_name' => $settings->institution_name,
            'logo_url' => $settings->logo_url ?? null,
            'exam_header_subtitle' => $settings->exam_header_subtitle ?? null,
            'setup_completed' => (bool) $settings->setup_completed,
            'core_features' => PermissionCatalog::CORE_FEATURES,
            // Only expose features actually licensed/enabled for this institution.
            'addon_features' => PermissionCatalog::enabledAddonFeatures(),
            'addon_management_mode' => 'provider_only',
            'ai_limits' => [
                'monthly_request_limit' => (int) ($settings->ai_monthly_request_limit ?? 100),
                'monthly_token_limit' => (int) ($settings->ai_monthly_token_limit ?? 250000),
                'max_input_chars' => (int) ($settings->ai_max_input_chars ?? 12000),
            ],
            'question_templates' => PermissionCatalog::QUESTION_TEMPLATES,
            'available_permissions' => PermissionCatalog::ALL_PERMISSIONS,
            'roles' => $roles,
        ]);
    }

    public function configure(Request $request): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();

        // Add-on modules are licensed exclusively by the Service Provider / Developer.
        if ($request->has('addon_features')) {
            return response()->json([
                'message' => 'تفعيل أو تعطيل الميزات الإضافية متاح لمقدم الخدمة (المطور) فقط حسب الاتفاق.',
            ], 403);
        }

        $validated = $request->validate([
            'institution_name' => ['required', 'string', 'min:3', 'max:180'],
            'logo_url' => ['nullable', 'string', 'max:2000000'],
            'exam_header_subtitle' => ['nullable', 'string', 'max:200'],
        ]);

        $logoUrl = isset($validated['logo_url']) ? trim((string) $validated['logo_url']) : null;
        if ($logoUrl === '') {
            $logoUrl = null;
        } elseif (
            $logoUrl !== null
            && !preg_match('/^(https?:\/\/|data:image\/(png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+\/=]+)$/i', $logoUrl)
        ) {
            return response()->json([
                'message' => 'صيغة شعار المؤسسة غير صالحة. يرجى رفع صورة (PNG/JPG/WebP) أو إدخال رابط http/https.',
            ], 422);
        }

        DB::table('institution_settings')->update([
            'institution_name' => $validated['institution_name'],
            'logo_url' => $logoUrl,
            'exam_header_subtitle' => $validated['exam_header_subtitle'] ?? null,
            'setup_completed' => true,
            'updated_at' => now(),
        ]);

        PermissionCatalog::clearCache();

        return response()->json([
            'message' => 'تم حفظ بيانات المؤسسة وترويسة الشعار والهيكل الإداري بنجاح.',
            'institution_name' => $validated['institution_name'],
            'logo_url' => $logoUrl,
            'exam_header_subtitle' => $validated['exam_header_subtitle'] ?? null,
        ]);
    }

    /**
     * Developer / Service Provider-only endpoint (enforced by ProviderAuthMiddleware).
     */
    public function provisionAddons(Request $request): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $validated = $request->validate([
            'addon_features' => ['nullable', 'array'],
            'plan_name' => ['nullable', 'string', 'in:custom,starter,academic,enterprise,demo'],
            'max_branches' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_students' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'license_expires_at' => ['nullable', 'date'],
            'ai_monthly_request_limit' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'ai_monthly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:50000000'],
            'ai_max_input_chars' => ['nullable', 'integer', 'min:200', 'max:50000'],
        ]);

        $allowedAddons = array_keys(PermissionCatalog::DEFAULT_ADDON_FEATURES);
        $current = PermissionCatalog::addonFeatures();

        $planName = $validated['plan_name'] ?? null;
        if ($planName && isset(PermissionCatalog::PLAN_PRESETS[$planName])) {
            $preset = PermissionCatalog::PLAN_PRESETS[$planName];
            $current = array_merge($current, $preset['features']);
        }

        if (!empty($validated['addon_features'])) {
            foreach ($allowedAddons as $key) {
                if (array_key_exists($key, $validated['addon_features'])) {
                    $current[$key] = (bool) $validated['addon_features'][$key];
                }
            }
        }

        $update = [
            'addon_features' => json_encode($current),
            'updated_at' => now(),
        ];

        if ($planName !== null) {
            $update['plan_name'] = $planName;
            if (isset(PermissionCatalog::PLAN_PRESETS[$planName])) {
                $preset = PermissionCatalog::PLAN_PRESETS[$planName];
                if (!array_key_exists('max_branches', $validated)) {
                    $update['max_branches'] = $preset['max_branches'];
                }
                if (!array_key_exists('max_students', $validated)) {
                    $update['max_students'] = $preset['max_students'];
                }
            }
        }
        if (array_key_exists('max_branches', $validated)) {
            $val = (int) $validated['max_branches'];
            $update['max_branches'] = $val > 0 ? $val : null;
        }
        if (array_key_exists('max_students', $validated)) {
            $val = (int) $validated['max_students'];
            $update['max_students'] = $val > 0 ? $val : null;
        }
        if (array_key_exists('license_expires_at', $validated)) {
            $update['license_expires_at'] = $validated['license_expires_at'];
        }

        foreach (['ai_monthly_request_limit', 'ai_monthly_token_limit', 'ai_max_input_chars'] as $quotaKey) {
            if (array_key_exists($quotaKey, $validated) && $validated[$quotaKey] !== null) {
                $update[$quotaKey] = (int) $validated[$quotaKey];
            }
        }

        DB::table('institution_settings')->update($update);

        PermissionCatalog::clearCache();

        return response()->json([
            'message' => 'تم تحديث ترخيص الميزات الإضافية للمؤسسة بواسطة مقدم الخدمة.',
            'addon_features' => $current,
            'license' => PermissionCatalog::licenseSummary(),
        ]);
    }

    public function updateRolePermissions(Request $request, string $code): JsonResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $role = DB::table('erp_roles')->where('code', $code)->first();
        if (!$role) {
            return response()->json(['message' => 'الدور غير موجود.'], 404);
        }

        $validated = $request->validate([
            'display_name_ar' => ['nullable', 'string', 'max:100'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'in:' . implode(',', PermissionCatalog::ALL_PERMISSIONS)],
        ]);

        $perms = array_values(array_unique($validated['permissions']));
        if ($code === 'super_admin' && !in_array('setup.manage', $perms, true)) {
            $perms[] = 'setup.manage';
        }

        DB::table('erp_roles')->where('code', $code)->update([
            'display_name_ar' => $validated['display_name_ar'] ?? $role->display_name_ar,
            'permissions' => json_encode($perms),
            'updated_at' => now(),
        ]);

        PermissionCatalog::clearCache();

        return response()->json([
            'code' => $code,
            'permissions' => $perms,
            'message' => 'تم تحديث صلاحيات الدور في الهيكل الإداري بنجاح.',
        ]);
    }
}
