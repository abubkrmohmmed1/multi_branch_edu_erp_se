<?php

namespace App\Http\Middleware;

use App\Services\PermissionCatalog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Switches SQLite database dynamically to an isolated per-requester demo file
 * when a valid `demo_workspace` cookie or `X-Demo-Workspace` header is present.
 */
class DemoTenantMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $demoKey = (string) ($request->header('X-Demo-Workspace') ?: $request->cookie('demo_workspace', ''));

        if ($demoKey !== '' && preg_match('/^[a-z0-9]{16,40}$/', $demoKey) === 1) {
            $demoPath = storage_path("app/demos/{$demoKey}.sqlite");
            if (is_file($demoPath)) {
                config([
                    'database.default' => 'sqlite',
                    'database.connections.sqlite.database' => $demoPath,
                ]);
                DB::purge('sqlite');
                DB::reconnect('sqlite');
                PermissionCatalog::clearCache();
                $request->attributes->set('is_demo_workspace', true);
                $request->attributes->set('demo_workspace_key', $demoKey);
            }
        }

        return $next($request);
    }
}
