<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use App\Services\Portal\PortalUsername;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $login = $request->input('email');
        if (is_string($login) && PortalUsername::isAlias(trim($login))) {
            $request->merge(['email' => strtolower(trim($login)).PortalUsername::LOGIN_SUFFIX]);
        }
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = DB::table('users')->where('email', $credentials['email'])->first();

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            AuditLogger::logAction(
                $request,
                'auth_login_failed',
                'user',
                $user?->id ? (int) $user->id : 0,
                ['email' => $credentials['email']],
                $user?->branch_id ? (int) $user->branch_id : null,
                [
                    'id' => $user?->id ? (int) $user->id : null,
                    'name' => $user?->name ?? $credentials['email'],
                    'role' => $user?->role ?? 'anonymous',
                    'branch_id' => $user?->branch_id ? (int) $user->branch_id : null,
                ]
            );
            return response()->json(['message' => 'بيانات الدخول غير صحيحة.'], 401);
        }

        $plainToken = Str::random(48);
        DB::table('api_tokens')->insert([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
        ]);

        AuditLogger::logAction(
            $request,
            'auth_login_success',
            'user',
            (int) $user->id,
            ['email' => $user->email],
            $user->branch_id ? (int) $user->branch_id : null,
            [
                'id' => (int) $user->id,
                'name' => $user->name,
                'role' => $user->role,
                'branch_id' => $user->branch_id ? (int) $user->branch_id : null,
            ]
        );

        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();
        $branch = $user->branch_id ? DB::table('branches')->where('id', $user->branch_id)->first() : null;

        return response()->json([
            'token' => $plainToken,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'branch_id' => $user->branch_id,
                'branch_name' => $branch?->name,
                'branch_currency' => $branch?->currency_code,
                'must_change_password' => (bool) ($user->must_change_password ?? false),
                'permissions' => PermissionCatalog::permissionsForRole($user->role),
            ],
            'institution' => [
                'name' => $settings?->institution_name ?? 'المؤسسة التعليمية',
                'logo_url' => $settings?->logo_url,
                'exam_header_subtitle' => $settings?->exam_header_subtitle,
                'setup_completed' => (bool) ($settings?->setup_completed ?? false),
                'addon_features' => PermissionCatalog::enabledAddonFeatures(),
                'addon_management_mode' => 'provider_only',
                'license' => PermissionCatalog::licenseSummary(),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $settings = DB::table('institution_settings')->first();
        return response()->json([
            'user' => $request->attributes->get('erp_user'),
            'institution' => [
                'name' => $settings?->institution_name ?? 'المؤسسة التعليمية',
                'logo_url' => $settings?->logo_url,
                'exam_header_subtitle' => $settings?->exam_header_subtitle,
                'setup_completed' => (bool) ($settings?->setup_completed ?? false),
                'addon_features' => PermissionCatalog::enabledAddonFeatures(),
                'addon_management_mode' => 'provider_only',
                'license' => PermissionCatalog::licenseSummary(),
            ],
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6', 'max:100', 'confirmed'],
        ]);

        $erpUser = $request->attributes->get('erp_user');
        $user = DB::table('users')->where('id', $erpUser['id'] ?? 0)->first();

        if (!$user || !Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'كلمة المرور الحالية غير صحيحة.'], 422);
        }

        if ($validated['new_password'] === '123' || Hash::check($validated['new_password'], $user->password)) {
            return response()->json(['message' => 'يرجى اختيار كلمة مرور جديدة مختلفة عن كلمة المرور المؤقتة أو الحالية.'], 422);
        }

        DB::table('users')->where('id', $user->id)->update([
            'password' => Hash::make($validated['new_password']),
            'must_change_password' => false,
            'updated_at' => now(),
        ]);

        // Revoke all other active API tokens for this user
        $currentBearer = $request->bearerToken();
        $revokeQuery = DB::table('api_tokens')->where('user_id', $user->id);
        if ($currentBearer) {
            $revokeQuery->where('token_hash', '!=', hash('sha256', $currentBearer));
        }
        $revokeQuery->delete();

        AuditLogger::logAction($request, 'auth_password_changed', 'user', (int) $user->id);

        return response()->json([
            'message' => 'تم تغيير كلمة المرور بنجاح.',
            'must_change_password' => false,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $bearer = $request->bearerToken();
        if ($bearer) {
            DB::table('api_tokens')->where('token_hash', hash('sha256', $bearer))->delete();
        }
        AuditLogger::logAction($request, 'auth_logout', 'user', (int) ($request->attributes->get('erp_user')['id'] ?? 0));
        return response()->json(['message' => 'تم تسجيل الخروج بنجاح.']);
    }
}
