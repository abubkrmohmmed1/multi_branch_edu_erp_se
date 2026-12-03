<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guarantees every mutating API request (POST/PUT/PATCH/DELETE) leaves an audit record
 * with the authenticated actor, role, branch, IP, and sanitized inputs if the controller
 * did not already emit a domain-specific audit entry.
 */
class AuditMutationMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $method = strtoupper($request->method());
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        if ($request->attributes->get('audit_logged', false) === true) {
            return $response;
        }

        // Only record mutations that succeeded or were explicitly rejected (skip 401 unauthenticated noise)
        $status = $response->getStatusCode();
        if ($status === 401) {
            return $response;
        }

        $path = trim($request->path(), '/');
        $segments = explode('/', $path);
        $entityType = $segments[2] ?? ($segments[0] ?? 'system');
        $entityId = null;
        foreach ($segments as $seg) {
            if (ctype_digit($seg)) {
                $entityId = (int) $seg;
                break;
            }
        }

        $branchId = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        $action = strtolower($method) . '_' . str_replace(['/', '-'], '_', preg_replace('#^api/v1/#', '', $path) ?? $path);

        AuditLogger::logAction(
            $request,
            $action,
            $entityType,
            $entityId,
            [
                'http_status' => $status,
                'path' => $path,
                'input' => $request->all(),
            ],
            $branchId
        );

        return $response;
    }
}
