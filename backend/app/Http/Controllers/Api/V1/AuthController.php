<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use App\Services\StaffRoles;
use App\Services\Portal\PortalUsername;
use App\Services\StaffCredentials;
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

        if (!$user || StaffCredentials::expired($user) || !Hash::check($credentials['password'], $user->password)) {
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
            'auth_version' => $user->auth_version,
            'expires_at' => StaffCredentials::resetRequired($user) ? $user->staff_invitation_expires_at : now()->addDays(7),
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

        $staffRoles = app(StaffRoles::class);
        $activeRole = $staffRoles->activeRole($user, null);
        $heldRoles = array_keys($staffRoles->switchableRoles($user));

        if (StaffCredentials::resetRequired($user) || $activeRole === 'teacher') {
            return response()->json([
                'token' => $plainToken,
                'user' => $this->limitedUser($user, $activeRole, $heldRoles),
            ])->header('Cache-Control', 'private, no-store');
        }

        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();
        $branch = $user->branch_id ? DB::table('branches')->where('id', $user->branch_id)->first() : null;

        return response()->json([
            'token' => $plainToken,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $activeRole,
                'active_role' => $activeRole,
                'roles' => $heldRoles,
                'branch_id' => $user->branch_id,
                'branch_name' => $branch?->name,
                'branch_currency' => $branch?->currency_code,
                'must_change_password' => (bool) ($user->must_change_password ?? false),
                'permissions' => PermissionCatalog::permissionsForRole($activeRole),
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

    private function limitedUser(object $user, ?string $activeRole = null, array $heldRoles = []): array
    {
        $activeRole = $activeRole ?? (string) $user->role;

        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'role' => $activeRole,
            'active_role' => $activeRole,
            'roles' => $heldRoles !== [] ? $heldRoles : [$activeRole],
            'must_change_password' => StaffCredentials::resetRequired($user),
            'permissions' => StaffCredentials::resetRequired($user) ? [] : PermissionCatalog::permissionsForRole($activeRole),
        ];
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->attributes->get('authenticated_user_record');
        $erpUser = $request->attributes->get('erp_user') ?? [];
        $activeRole = (string) ($erpUser['active_role'] ?? $user->role);
        if (StaffCredentials::resetRequired($user) || $activeRole === 'teacher') {
            return response()->json(['user' => $this->limitedUser($user, $activeRole, $erpUser['roles'] ?? [])])
                ->header('Cache-Control', 'private, no-store');
        }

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

    /** تبديل الواجهة الشغّالة لحساب واحد فيه أكتر من دور. */
    public function activeRole(Request $request): JsonResponse
    {
        $user = $request->attributes->get('authenticated_user_record');
        $roles = app(StaffRoles::class);
        $data = $request->validate(['role' => ['required', 'string', 'max:48']]);
        $held = array_keys($roles->switchableRoles($user));
        if (! in_array($data['role'], $held, true)) {
            return response()->json(['message' => 'الدور المطلوب غير مسند لهذا الحساب.'], 403);
        }
        AuditLogger::logAction($request, 'active_role_switched', 'user', (int) $user->id, [
            'active_role' => $data['role'],
        ], $user->branch_id !== null ? (int) $user->branch_id : null, [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'role' => $data['role'],
            'branch_id' => $user->branch_id !== null ? (int) $user->branch_id : null,
        ]);

        return response()->json([
            'active_role' => $data['role'],
            'roles' => $held,
            'permissions' => PermissionCatalog::permissionsForRole($data['role']),
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->attributes->get('authenticated_user_record');
        $minimum = StaffCredentials::isStaff($user) ? 12 : 6;
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', "min:$minimum", 'max:72', 'confirmed',
                function (string $attribute, string $value, \Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail('كلمة المرور طويلة جداً.');
                    }
                }],
        ]);
        $tokenHash = hash('sha256', $request->bearerToken());
        StaffCredentials::change($user, $validated['current_password'], $validated['new_password'], $tokenHash);
        if (StaffCredentials::resetRequired($user)) {
            DB::table('api_tokens')->where(['user_id' => $user->id, 'token_hash' => $tokenHash])->update(['expires_at' => now()->addDays(7)]);
        }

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
