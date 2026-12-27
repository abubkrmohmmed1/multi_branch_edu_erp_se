<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Centralized audit trail logger capturing who performed every action,
 * their role, branch, IP address, user-agent, and sanitized payload.
 */
class AuditLogger
{
    private const REDACTED_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'new_password_confirmation',
        'provider_key',
        'pdf_base64',
        'receipt_image_base64',
        'logo_url',
        'token',
        'invitation_code',
        'answer_key',
    ];

    public static function logAction(
        ?Request $request,
        string $action,
        string $entityType,
        ?int $entityId = null,
        array $payload = [],
        ?int $branchId = null,
        ?array $actorOverride = null
    ): void {
        $actor = self::resolveActor($request, $actorOverride);
        $resolvedBranch = $branchId ?? $actor['branch_id'];

        $sanitized = self::sanitizePayload($payload);

        DB::table('audit_logs')->insert([
            'branch_id' => $resolvedBranch,
            'user_id' => $actor['id'],
            'actor_name' => $actor['name'],
            'actor_role' => $actor['role'],
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 250) : null,
            'action' => mb_substr($action, 0, 120),
            'entity_type' => mb_substr($entityType, 0, 80),
            'entity_id' => $entityId ?? 0,
            'payload' => empty($sanitized) ? null : json_encode($sanitized, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        if ($request) {
            $request->attributes->set('audit_logged', true);
        }
    }

    public static function sanitizePayload(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $lower = strtolower((string) $key);
            if (in_array($lower, self::REDACTED_KEYS, true)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = self::sanitizePayload($value);
            } elseif (is_string($value) && strlen($value) > 500) {
                $clean[$key] = mb_substr($value, 0, 200) . '...[truncated]';
            } else {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    private static function resolveActor(?Request $request, ?array $actorOverride): array
    {
        if ($actorOverride !== null) {
            return [
                'id' => isset($actorOverride['id']) ? (int) $actorOverride['id'] : null,
                'name' => $actorOverride['name'] ?? null,
                'role' => $actorOverride['role'] ?? null,
                'branch_id' => isset($actorOverride['branch_id']) ? (int) $actorOverride['branch_id'] : null,
            ];
        }

        if ($request) {
            $erpUser = $request->attributes->get('erp_user');
            if (is_array($erpUser)) {
                return [
                    'id' => isset($erpUser['id']) ? (int) $erpUser['id'] : null,
                    'name' => $erpUser['name'] ?? null,
                    'role' => $erpUser['role'] ?? null,
                    'branch_id' => isset($erpUser['branch_id']) ? (int) $erpUser['branch_id'] : null,
                ];
            }

            if ($request->hasSession()) {
                $adminId = $request->session()->get('admin_user_id');
                if ($adminId) {
                    $u = DB::table('users')->where('id', (int) $adminId)->first(['id', 'name', 'role', 'branch_id']);
                    if ($u) {
                        return [
                            'id' => (int) $u->id,
                            'name' => $u->name,
                            'role' => $request->session()->get('admin_active_role') ?: $u->role,
                            'branch_id' => $u->branch_id !== null ? (int) $u->branch_id : null,
                        ];
                    }
                }
                if ($request->session()->get('provider_console_authenticated')) {
                    return [
                        'id' => null,
                        'name' => 'Service Provider',
                        'role' => 'provider',
                        'branch_id' => null,
                    ];
                }
            }
        }

        return [
            'id' => null,
            'name' => 'System',
            'role' => 'system',
            'branch_id' => null,
        ];
    }
}
